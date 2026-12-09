import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/branch_operation_mutex.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:cryptography/cryptography.dart';
import 'package:uuid/uuid.dart';

/// One outstanding online command per user. A timeout is not proof that the
/// server failed. Retain the exact command/key for idempotent retry.
class MobileBranchTransferJournal {
  const MobileBranchTransferJournal(
    this.grants,
    this.registrations,
    this.store,
    this.transport,
  );
  final MobileBranchGrantStore grants;
  final MobileRegistrationRepository registrations;
  final SecureStore store;
  final HttpMobileSyncTransport transport;

  Future<T> _exclusive<T>(Future<T> Function() fn) =>
      BranchOperationMutex.run(fn);

  Future<String> _key(String tenant, String user) async {
    final digest = await Sha256().hash(
      utf8.encode(jsonEncode(['branch-transfer-v1', tenant, user])),
    );
    return 'pharmacy.branch.transfer.${base64UrlEncode(digest.bytes)}';
  }

  Future<void> _assertSalesSettled(VerifiedMobileBranchGrant grant) async {
    final commandDigest = await Sha256().hash(
      utf8.encode(
        jsonEncode([
          'branch-command-v1',
          grant.scope.tenantId,
          grant.scope.userId,
        ]),
      ),
    );
    if (await store.read(
          'pharmacy.branch.command.${base64UrlEncode(commandDigest.bytes)}',
        ) !=
        null) {
      throw const MobileSyncException(
        'Resolve the retained branch command before transferring stock.',
      );
    }
    final digest = await Sha256().hash(
      utf8.encode(
        jsonEncode([
          'branch-pending-v1',
          grant.scope.tenantId,
          grant.scope.userId,
        ]),
      ),
    );
    final pending = await store.read(
      'pharmacy.branch.pending.${base64UrlEncode(digest.bytes)}',
    );
    if (pending != null && jsonEncode(jsonDecode(pending)) != '[]') {
      throw const MobileSyncException(
        'Synchronize or reconcile pending sales before stock transfers.',
      );
    }
    final legacy = PharmacyDatabase.forScope(
      LocalDatabaseScope.forTenant(grant.scope.tenantId),
    );
    try {
      final status = await MobileSyncRepository(legacy).status();
      if (status.pending != 0 || status.rejected != 0) {
        throw const MobileSyncException(
          'Reconcile retained transactions before stock transfers.',
        );
      }
    } finally {
      await legacy.close();
    }
  }

  void _validate(
    VerifiedMobileBranchGrant grant,
    String branch,
    String? transfer,
    String? action,
    Map<String, Object?> payload,
  ) {
    final selected = grant.scope.locationsFor(branch);
    final id = RegExp(r'^[0-9A-HJKMNP-TV-Z]{26}$', caseSensitive: false);
    final permission = action == null
        ? 'request'
        : action == 'cancel'
        ? 'approve'
        : action;
    if (selected.isEmpty ||
        !id.hasMatch(branch) ||
        !grant.scope.permissions.contains('transfers.$permission') ||
        (action == null &&
            (transfer != null ||
                !selected.contains(payload['source_location_id']) ||
                !grant.scope.locations.containsKey(
                  payload['destination_location_id'],
                ) ||
                payload['destination_location_id'] ==
                    payload['source_location_id'])) ||
        (action != null &&
            (!{'approve', 'cancel', 'dispatch', 'receive'}.contains(action) ||
                transfer == null ||
                !id.hasMatch(transfer)))) {
      throw const MobileSyncException('Invalid or unauthorized transfer.');
    }
    if (action == null || action == 'receive') {
      final lines = payload['lines'];
      if (lines is! List || lines.isEmpty || lines.length > 100) {
        throw const FormatException('Transfer lines required.');
      }
      final seen = <String>{};
      for (final line in lines) {
        final key = action == null ? 'source_batch_id' : 'line_id';
        if (line is! Map ||
            line[key] is! String ||
            !id.hasMatch(line[key] as String) ||
            !seen.add(line[key] as String) ||
            line['quantity'] is! String ||
            !RegExp(r'^\d{1,12}(?:\.\d{1,4})?$')
                .hasMatch(line['quantity'] as String) ||
            !FixedDecimal.parse(line['quantity'] as String).isPositive) {
          throw const FormatException('Invalid transfer quantity or line.');
        }
      }
    } else if (payload['lines'] != null) {
      throw const FormatException('Unexpected transfer lines.');
    }
  }

  Future<bool> hasPending() async {
    final grant = await grants.authorize();
    return await store.read(
          await _key(grant.scope.tenantId, grant.scope.userId),
        ) !=
        null;
  }

  Future<Map<String, dynamic>> submit({
    required String branch,
    String? transfer,
    String? action,
    required Map<String, Object?> payload,
  }) => _exclusive(() async {
    final grant = await grants.authorize();
    final key = await _key(grant.scope.tenantId, grant.scope.userId);
    if (await store.read(key) != null) {
      throw const MobileSyncException(
        'Retry the original transfer command before creating another.',
      );
    }
    _validate(grant, branch, transfer, action, payload);
    await _assertSalesSettled(grant);
    final record = <String, dynamic>{
      'v': 1,
      'branch': branch,
      'transfer': transfer,
      'action': action,
      'revision': grant.scope.revision,
      'activation': grant.scope.activationId,
      'device': grant.deviceId,
      'payload': {...payload, 'action_key': const Uuid().v4()},
    };
    // Persist before network transmission; do not overwrite on error.
    await store.write(key, jsonEncode(record));
    return _send(key, record);
  });

  Future<Map<String, dynamic>> retry() => _exclusive(() async {
    final grant = await grants.authorize();
    final key = await _key(grant.scope.tenantId, grant.scope.userId);
    final raw = await store.read(key);
    if (raw == null) {
      throw const MobileSyncException('No outstanding transfer command.');
    }
    final record = jsonDecode(raw);
    if (record is! Map<String, dynamic>) {
      throw const MobileSyncException('Invalid retained transfer command.');
    }
    return _send(key, record);
  });

  Future<Map<String, dynamic>> _send(
    String key,
    Map<String, dynamic> record,
  ) async {
    final grant = await grants.authorize();
    final registration = await registrations.load();
    if (registration == null ||
        !registration.releasedProtocol ||
        !grant.scope.matches(registration) ||
        registration.deviceId != grant.deviceId ||
        !grant.scope.hasCurrentPermissions(registration) ||
        key != await _key(grant.scope.tenantId, grant.scope.userId) ||
        record['v'] != 1 ||
        record['revision'] != grant.scope.revision ||
        record['activation'] != grant.scope.activationId ||
        record['device'] != grant.deviceId ||
        record['branch'] is! String ||
        record['payload'] is! Map<String, dynamic>) {
      throw const MobileSyncException(
        'Transfer authority changed; original command retained for reconciliation.',
      );
    }
    _validate(
      grant,
      record['branch'] as String,
      record['transfer'] as String?,
      record['action'] as String?,
      record['payload'] as Map<String, dynamic>,
    );
    await _assertSalesSettled(grant);
    await store.write('$key.stock_epoch', const Uuid().v4());
    final result = await transport.branchTransfer(
      registration: registration,
      scope: grant.scope,
      branchId: record['branch'] as String,
      transferId: record['transfer'] as String?,
      action: record['action'] as String?,
      command: record['payload'] as Map<String, dynamic>,
    );
    final current = await grants.authorize();
    if (current.scope.revision != grant.scope.revision ||
        current.scope.userId != grant.scope.userId ||
        current.scope.tenantId != grant.scope.tenantId ||
        current.scope.activationId != grant.scope.activationId ||
        current.deviceId != grant.deviceId ||
        current.issuedAt != grant.issuedAt) {
      throw const MobileSyncException(
        'Transfer confirmation requires reconciliation; original key retained.',
      );
    }
    await store.delete(key);
    return result;
  }
}
