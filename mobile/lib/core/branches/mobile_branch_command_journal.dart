import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/branch_operation_mutex.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:cryptography/cryptography.dart';
import 'package:uuid/uuid.dart';

typedef BranchCommandSender = Future<SyncPushResult> Function(
  MobileRegistration registration,
  VerifiedMobileBranchGrant grant,
  MobileBranchCommand command,
);

/// One durable command per tenant/user. A timeout is not proof of rollback.
/// Do not discard, rewrite or silently resubmit rejected financial events.
class MobileBranchCommandJournal {
  MobileBranchCommandJournal({
    required this.grants,
    required this.registrations,
    required this.store,
    required this.send,
    PharmacyDatabase Function(LocalDatabaseScope)? openDatabase,
  }) : openDatabase = openDatabase ?? PharmacyDatabase.forScope;

  factory MobileBranchCommandJournal.cloud({
    required MobileBranchGrantStore grants,
    required MobileRegistrationRepository registrations,
    required SecureStore store,
    required HttpMobileSyncTransport transport,
  }) => MobileBranchCommandJournal(
    grants: grants,
    registrations: registrations,
    store: store,
    send: (registration, grant, command) => transport.pushBranchCommand(
      registration: registration,
      scope: grant.scope,
      command: command,
    ),
  );

  final MobileBranchGrantStore grants;
  final MobileRegistrationRepository registrations;
  final SecureStore store;
  final BranchCommandSender send;
  final PharmacyDatabase Function(LocalDatabaseScope) openDatabase;

  static Future<String> _key(
    String namespace,
    String prefix,
    String tenant,
    String user,
  ) async {
    final digest = await Sha256().hash(
      utf8.encode(jsonEncode([namespace, tenant, user])),
    );
    return '$prefix.${base64UrlEncode(digest.bytes)}';
  }

  static Future<String> pendingKey(String tenant, String user) =>
      _key('branch-command-v1', 'pharmacy.branch.command', tenant, user);

  static Future<String> transferKey(String tenant, String user) =>
      _key('branch-transfer-v1', 'pharmacy.branch.transfer', tenant, user);

  static Future<void> assertNoPending(
    SecureStore store,
    String tenant,
    String user,
  ) async {
    if (await store.read(await pendingKey(tenant, user)) != null) {
      throw const MobileSyncException(
        'Resolve the retained branch command before changing stock or posting another transaction.',
      );
    }
  }

  Future<void> _assertSettled(VerifiedMobileBranchGrant grant) async {
    final tenant = grant.scope.tenantId, user = grant.scope.userId;
    final salesKey = await _key(
      'branch-pending-v1',
      'pharmacy.branch.pending',
      tenant,
      user,
    );
    final pending = await store.read(salesKey);
    if (pending != null && jsonEncode(jsonDecode(pending)) != '[]') {
      throw const MobileSyncException(
        'Synchronize or reconcile original sales before this command.',
      );
    }
    if (await store.read(await transferKey(tenant, user)) != null) {
      throw const MobileSyncException(
        'Resolve the original stock transfer first.',
      );
    }
    final legacy = openDatabase(LocalDatabaseScope.forTenant(tenant));
    try {
      final status = await MobileSyncRepository(legacy).status();
      if (status.pending != 0 || status.rejected != 0) {
        throw const MobileSyncException(
          'Retained tenant transactions require reconciliation.',
        );
      }
    } finally {
      await legacy.close();
    }
  }

  Future<MobileRegistration> _registration(
    VerifiedMobileBranchGrant grant,
  ) async {
    final registration = await registrations.load();
    if (registration == null ||
        !registration.releasedProtocol ||
        !grant.scope.matches(registration) ||
        !grant.scope.hasCurrentPermissions(registration) ||
        registration.deviceId != grant.deviceId) {
      throw const MobileSyncException(
        'Released branch command authority is unavailable.',
      );
    }
    return registration;
  }

  Future<Map<String, dynamic>?> pending() async {
    final grant = await grants.authorize();
    await _registration(grant);
    final raw = await store.read(
      await pendingKey(grant.scope.tenantId, grant.scope.userId),
    );
    if (raw == null) return null;
    final record = jsonDecode(raw);
    if (record is! Map<String, dynamic> ||
        record['v'] != 1 ||
        record['tenant'] != grant.scope.tenantId ||
        record['user'] != grant.scope.userId ||
        record['command'] is! Map<String, dynamic>) {
      throw const MobileSyncException('Invalid retained branch command.');
    }
    final rawCommand = record['command'] as Map<String, dynamic>;
    final summary = <String, dynamic>{
      'type': rawCommand['type'],
      'key': rawCommand['key'],
      'status': record['status'],
      'revision_changed': record['revision'] != grant.scope.revision,
      'can_retry': false,
    };
    if (record['activation'] != grant.scope.activationId ||
        record['device'] != grant.deviceId) {
      return summary;
    }
    try {
      final command = MobileBranchCommand.fromRecord(rawCommand, grant.scope);
      final payload = command.details;
      summary.addAll({
        'can_retry': true,
        'branch': grant.scope.branches[command.branch],
        'location': grant.scope.locations[command.location]?.name,
        if (payload['amount'] != null) 'amount': payload['amount'],
        if (payload['expected_total'] != null)
          'amount': payload['expected_total'],
        if (payload['quantity'] != null) 'quantity': payload['quantity'],
        if (payload['quantity_delta'] != null)
          'quantity': payload['quantity_delta'],
        if (payload['lines'] is List)
          'line_count': (payload['lines'] as List).length,
      });
    } catch (_) {
      // Retain the original key but never display or transmit details of a
      // command whose original branch/permissions are no longer authorized.
    }
    return summary;
  }

  Future<SyncPushResult> submit({
    required MobileBranchCommandType type,
    required String branch,
    required String location,
    required Map<String, Object?> details,
  }) => BranchOperationMutex.run(() async {
    final grant = await grants.authorize();
    await _registration(grant);
    final tenant = grant.scope.tenantId, user = grant.scope.userId;
    await assertNoPending(store, tenant, user);
    await _assertSettled(grant);
    final command = MobileBranchCommand.create(
      type: type,
      scope: grant.scope,
      branch: branch,
      location: location,
      key: const Uuid().v4(),
      details: details,
    );
    final key = await pendingKey(tenant, user);
    final record = <String, dynamic>{
      'v': 1,
      'tenant': tenant,
      'user': user,
      'activation': grant.scope.activationId,
      'device': grant.deviceId,
      'revision': grant.scope.revision,
      'status': 'pending',
      'command': command.toRecord(),
    };
    // Save before performing any request, then use exactly this record.
    await store.write(key, jsonEncode(record));
    return _send(key, record, allowScopeChange: false);
  });

  /// Explicit user-selected retry only. After a revision change the user must
  /// review and affirm the original command; the original payload/key remain.
  Future<SyncPushResult> retry({bool allowScopeChange = false}) =>
      BranchOperationMutex.run(() async {
        final grant = await grants.authorize();
        final key = await pendingKey(grant.scope.tenantId, grant.scope.userId);
        final raw = await store.read(key);
        if (raw == null) {
          throw const MobileSyncException('No retained branch command.');
        }
        final record = jsonDecode(raw);
        if (record is! Map<String, dynamic>) {
          throw const MobileSyncException('Invalid retained command.');
        }
        return _send(key, record, allowScopeChange: allowScopeChange);
      });

  Future<SyncPushResult> _send(
    String key,
    Map<String, dynamic> record, {
    required bool allowScopeChange,
  }) async {
    final grant = await grants.authorize();
    final registration = await _registration(grant);
    final tenant = grant.scope.tenantId, user = grant.scope.userId;
    if (record['v'] != 1 ||
        record['tenant'] != tenant ||
        record['user'] != user ||
        record['device'] != grant.deviceId ||
        record['activation'] != grant.scope.activationId ||
        record['revision'] is! String ||
        (!allowScopeChange && record['revision'] != grant.scope.revision) ||
        key != await pendingKey(tenant, user) ||
        record['command'] is! Map<String, dynamic>) {
      throw const MobileSyncException(
        'Original command authority changed; retained for review.',
      );
    }
    final command = MobileBranchCommand.fromRecord(
      record['command'] as Map<String, dynamic>,
      grant.scope,
    );
    await _assertSettled(grant);
    // All commands may change balances or stock. Advance the existing stock
    // fence before sending, even when the acknowledgement is lost.
    final stockKey = await transferKey(tenant, user);
    await store.write('$stockKey.stock_epoch', const Uuid().v4());
    final result = await send(registration, grant, command);
    if (result.idempotencyKey != command.key ||
        !{'accepted', 'rejected'}.contains(result.status) ||
        (result.accepted &&
            (result.serverId == null || result.serverId!.isEmpty))) {
      throw const MobileSyncException(
        'Original command confirmation unavailable.',
      );
    }
    final current = await grants.authorize();
    if (current.scope.tenantId != tenant ||
        current.scope.userId != user ||
        current.scope.activationId != grant.scope.activationId ||
        current.deviceId != grant.deviceId ||
        current.scope.revision != grant.scope.revision ||
        current.issuedAt != grant.issuedAt) {
      throw const MobileSyncException(
        'Authority changed while confirming the command. Original key retained.',
      );
    }
    await _registration(current);
    if (result.accepted) {
      await store.delete(key);
    } else {
      // Never show server-supplied payloads, and never treat rejection as a
      // license to invent a new key. An operator must reconcile explicitly.
      await store.write(
        key,
        jsonEncode({
          ...record,
          'status': 'rejected',
          'code': result.code,
          'retryable': result.retryable,
        }),
      );
    }
    return result;
  }
}
