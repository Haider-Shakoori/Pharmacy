import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_read_workspace.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

/// The selected branch is never itself an authorization. All operations
/// reacquire the signed grant, including after network I/O.
class MobileBranchSession {
  MobileBranchSession({
    required this.grants,
    required this.registrations,
    required this.transport,
    BranchDatabaseOpener? openDatabase,
  }) {
    workspace = MobileBranchReadWorkspace(
      grants: grants,
      openDatabase: openDatabase,
      loadPage: (grant, stream, cursor) async => transport.pullBranchPreview(
        registration: await _registration(grant),
        scope: grant.scope,
        stream: stream,
        cursor: cursor,
      ),
    );
  }

  final MobileBranchGrantStore grants;
  final MobileRegistrationRepository registrations;
  final HttpMobileSyncTransport transport;
  late final MobileBranchReadWorkspace workspace;
  String? _branch;
  bool _busy = false;

  Future<T> _exclusive<T>(Future<T> Function() action) async {
    if (_busy) throw const MobileSyncException('Branch operation in progress.');
    _busy = true;
    try {
      return await action();
    } finally {
      _busy = false;
    }
  }

  Future<MobileRegistration> _registration(
    VerifiedMobileBranchGrant grant,
  ) async {
    final current = await registrations.load();
    if (current == null ||
        !current.releasedProtocol ||
        !grant.scope.matches(current) ||
        !grant.scope.hasCurrentPermissions(current) ||
        current.deviceId != grant.deviceId ||
        current.branchAuthority?['token'] != grant.token) {
      throw const MobileSyncException('Branch session changed.');
    }
    return current;
  }

  Future<VerifiedMobileBranchGrant> initialize() => _exclusive(() async {
    await grants.installCurrentReleased();
    final grant = await grants.authorize();
    await _registration(grant);
    final allowed = grant.scope.branches.keys
        .where((id) => grant.scope.locationsFor(id).isNotEmpty)
        .toList();
    if (!allowed.contains(_branch)) {
      _branch = allowed.length == 1 ? allowed.single : null;
    }
    return grant;
  });

  Future<void> select(String branch) => _exclusive(() async {
    final grant = await grants.authorize();
    await _registration(grant);
    await grant.databaseScope(branch);
    _branch = branch;
  });

  Future<String?> selected() async {
    final grant = await grants.authorize();
    await _registration(grant);
    final branch = _branch;
    if (branch != null) await grant.databaseScope(branch);
    return branch;
  }

  Future<VerifiedMobileBranchGrant> _current(String branch) async {
    final grant = await grants.authorize();
    if (_branch != branch)
      throw const MobileSyncException('Select a branch first.');
    await grant.databaseScope(branch);
    await _registration(grant);
    return grant;
  }

  Future<void> _unchanged(
    VerifiedMobileBranchGrant before,
    String branch,
  ) async {
    final after = await _current(branch);
    if (before.scope.revision != after.scope.revision ||
        before.scope.tenantId != after.scope.tenantId ||
        before.scope.userId != after.scope.userId ||
        before.scope.activationId != after.scope.activationId ||
        before.deviceId != after.deviceId ||
        before.issuedAt != after.issuedAt ||
        before.token != after.token) {
      throw const MobileSyncException(
        'Branch authority changed during operation.',
      );
    }
  }

  Future<List<Map<String, dynamic>>> read(String branch, String stream) =>
      _exclusive(() async {
        final grant = await _current(branch);
        final rows = await workspace.rows(branch, stream);
        await _unchanged(grant, branch);
        return rows;
      });

  Future<bool> refresh(String branch, String stream) => _exclusive(() async {
    final grant = await _current(branch);
    final more = await workspace.refreshPage(branch, stream);
    await _unchanged(grant, branch);
    return more;
  });

  Future<Map<String, dynamic>> report(String branch, String from, String to) =>
      _exclusive(() async {
        final grant = await _current(branch);
        final result = await transport.branchFinancialReport(
          registration: await _registration(grant),
          scope: grant.scope,
          branch: branch,
          from: from,
          to: to,
        );
        await _unchanged(grant, branch);
        return result;
      });

  Future<Map<String, dynamic>> transfer(
    String branch,
    String action,
    Map<String, Object?> body, {
    String? transferId,
  }) => _exclusive(() async {
    final grant = await _current(branch);
    final result = await transport.branchTransferCommand(
      registration: await _registration(grant),
      scope: grant.scope,
      branch: branch,
      action: action,
      transfer: transferId,
      body: body,
    );
    await _unchanged(grant, branch);
    return result;
  });

  /// The caller provides original queued sales, never rewritten identities.
  /// The caller owns durable acknowledgement/retry in the originating DB.
  Future<List<SyncPushResult>> pushSales(
    String branch,
    List<SyncOutboxEvent> events,
  ) => _exclusive(() async {
    final grant = await _current(branch);
    final results = await transport.pushBranchSales(
      registration: await _registration(grant),
      scope: grant.scope,
      branch: branch,
      events: events,
    );
    await _unchanged(grant, branch);
    return results;
  });
}
