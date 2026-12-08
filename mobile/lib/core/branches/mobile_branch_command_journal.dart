import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/branch_command_policy.dart';
import 'package:businessos_pharmacy/core/branches/branch_operation_mutex.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:cryptography/cryptography.dart';
import 'package:uuid/uuid.dart';

/// Commands do not speculate on local stock or balances. Persist the original
/// request before IO, and retain a durable receipt before clearing pending work.
class MobileBranchCommandJournal {
  const MobileBranchCommandJournal(
    this.grants,
    this.registrations,
    this.store,
    this.transport,
  );
  final MobileBranchGrantStore grants;
  final MobileRegistrationRepository registrations;
  final SecureStore store;
  final HttpMobileSyncTransport transport;

  Future<String> _key(VerifiedMobileBranchGrant grant) async {
    final digest = await Sha256().hash(
      utf8.encode(
        jsonEncode([
          'branch-command-v1',
          grant.scope.tenantId,
          grant.scope.userId,
        ]),
      ),
    );
    return 'pharmacy.branch.command.${base64UrlEncode(digest.bytes)}';
  }

  Future<Map<String, dynamic>?> pending() => BranchOperationMutex.run(() async {
    final grant = await grants.authorize();
    return _read(await _key(grant));
  });

  Future<Map<String, dynamic>?> _read(String key) async {
    final raw = await store.read(key);
    if (raw == null) return null;
    final data = jsonDecode(raw);
    if (data is! Map<String, dynamic> ||
        data['v'] != 1 ||
        data['payload'] is! Map<String, dynamic>) {
      throw const FormatException('Retained command requires reconciliation.');
    }
    return data;
  }

  Future<String> _relatedKey(
    VerifiedMobileBranchGrant grant,
    String purpose,
    String prefix,
  ) async {
    final digest = await Sha256().hash(
      utf8.encode(
        jsonEncode([purpose, grant.scope.tenantId, grant.scope.userId]),
      ),
    );
    return '$prefix.${base64UrlEncode(digest.bytes)}';
  }

  Future<void> enqueue(
    String branch,
    String location,
    String type,
    Map<String, dynamic> payload,
  ) => BranchOperationMutex.run(() async {
    final grant = await grants.authorize();
    final key = await _key(grant);
    if (await store.read(key) != null) {
      throw const MobileSyncException(
        'Resolve the retained command before creating another.',
      );
    }
    if (!grant.scope.locationsFor(branch).contains(location) ||
        !BranchCommandPolicy.allowed(type, payload, grant.scope.permissions)) {
      throw const MobileSyncException('Branch command permission denied.');
    }
    final transfers = await _relatedKey(
      grant,
      'branch-transfer-v1',
      'pharmacy.branch.transfer',
    );
    final sales = await _relatedKey(
      grant,
      'branch-pending-v1',
      'pharmacy.branch.pending',
    );
    final pendingSales = await store.read(sales);
    if (await store.read(transfers) != null ||
        pendingSales != null && jsonEncode(jsonDecode(pendingSales)) != '[]') {
      throw const MobileSyncException(
        'Synchronize retained sales and transfers before creating another request.',
      );
    }
    final csvImport = type == 'native.csv.import.v1';
    if (csvImport) {
      final user = await registrations.load();
      final csv = payload['csv'];
      if (user == null ||
          !user.supportsNativeCsv ||
          user.accessExpired ||
          !grant.scope.matches(user) ||
          (payload['kind'] == 'medicines' && grant.scope.mode != 'all') ||
          csv is! String ||
          csv.isEmpty ||
          utf8.encode(csv).length > 48000) {
        throw const MobileSyncException(
          'Refresh authority or reduce the CSV file to 48 KB.',
        );
      }
    }
    final versionedPurchase = {
      'purchase.return.v1',
      'purchase.correction.v1',
      'purchase.correction.complete.v1',
    }.contains(type);
    if (versionedPurchase) {
      final user = await registrations.load();
      if (user == null ||
          !grant.scope.matches(user) ||
          user.accessExpired ||
          user.serverBusinessDate == null ||
          payload['business_date'] != user.serverBusinessDate ||
          (type == 'purchase.return.v1' && !user.supportsPurchaseReturn) ||
          (type != 'purchase.return.v1' && !user.supportsPurchaseCorrection)) {
        throw const MobileSyncException(
          'Refresh current purchasing authorization.',
        );
      }
    }
    final id = const Uuid().v4();
    final data = <String, dynamic>{
      'v': 1,
      'tenant': grant.scope.tenantId,
      'user': grant.scope.userId,
      'branch': branch,
      'location': location,
      'activation': grant.scope.activationId,
      'device': grant.deviceId,
      'revision': grant.scope.revision,
      'id': id,
      'type': type,
      'state': 'pending',
      'attempts': 0,
      'payload': {
        ...payload,
        if (type == 'sale.completed') 'cashier_user_id': grant.scope.userId,
        'idempotency_key': id,
        'actor_id': grant.scope.userId,
        if (versionedPurchase || csvImport)
          'scope_revision': grant.scope.revision,
        if ((versionedPurchase && type != 'purchase.correction.complete.v1') ||
            type == 'mobile.supplier.credit_note')
          'location_id': location
        else
          'stock_location_id': location,
      },
    };
    final encoded = jsonEncode(data);
    if (utf8.encode(encoded).length > 65536) {
      throw const FormatException('Command is too large. Reduce its lines.');
    }
    await store.write(key, encoded);
  });

  Future<void> archiveRejected() => BranchOperationMutex.run(() async {
    final grant = await grants.authorize();
    final key = await _key(grant);
    final data = await _read(key);
    if (data == null ||
        data['state'] != 'rejected' ||
        data['device'] != grant.deviceId) {
      throw const MobileSyncException(
        'Only a confirmed rejected request can be corrected.',
      );
    }
    data['state'] = 'withdrawn_after_rejection';
    await store.write('$key.receipt.${data['id']}', jsonEncode(data));
    await store.delete(key);
  });

  Future<SyncPushResult?> retry({bool automatic = false}) =>
      BranchOperationMutex.run(() async {
        final grant = await grants.authorize();
        final key = await _key(grant);
        final data = await _read(key);
        if (data == null) return null;
        if (data['tenant'] != grant.scope.tenantId ||
            data['user'] != grant.scope.userId ||
            data['device'] != grant.deviceId ||
            data['branch'] is! String ||
            !grant.scope
                .locationsFor(data['branch'] as String)
                .contains(data['location'])) {
          throw const MobileSyncException(
            'Original branch access is required. Command retained.',
          );
        }
        final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;
        if (automatic &&
            (data['state'] == 'rejected' ||
                (data['next_attempt'] is int &&
                    now < (data['next_attempt'] as int)))) {
          return null;
        }
        final registration = await registrations.load();
        if (registration == null || !grant.scope.matches(registration)) {
          throw const MobileSyncException(
            'Sign in to the original account to retry.',
          );
        }
        final versionedPurchase = {
          'purchase.return.v1',
          'purchase.correction.v1',
          'purchase.correction.complete.v1',
        }.contains(data['type']);
        final csvImport = data['type'] == 'native.csv.import.v1';
        if ((versionedPurchase || csvImport) &&
            data['revision'] != grant.scope.revision) {
          throw const MobileSyncException(
            'Original purchasing scope changed. Command retained for review.',
          );
        }
        final attempts = ((data['attempts'] as int? ?? 0) + 1).clamp(1, 12);
        data['attempts'] = attempts;
        data['next_attempt'] =
            now + (30 * (1 << (attempts - 1))).clamp(30, 21600);
        await store.write(key, jsonEncode(data));
        await store.write('$key.stock_epoch', const Uuid().v4());
        final result = csvImport
            ? await transport.nativeCsvImport(
                registration: registration,
                scope: grant.scope,
                branch: data['branch'] as String,
                location: data['location'] as String,
                key: data['id'] as String,
                payload: data['payload'] as Map<String, dynamic>,
              )
            : await transport.pushBranchCommand(
                registration: registration,
                scope: grant.scope,
                branchId: data['branch'] as String,
                event: SyncOutboxEvent(
                  idempotencyKey: data['id'] as String,
                  aggregateId: data['id'] as String,
                  eventType: data['type'] as String,
                  payload: data['payload'] as Map<String, dynamic>,
                ),
              );
        final current = await grants.authorize();
        if (!current.scope.matches(registration) ||
            current.scope.revision != grant.scope.revision) {
          throw const MobileSyncException(
            'Authority changed; original command retained.',
          );
        }
        data['state'] = result.accepted ? 'accepted' : 'rejected';
        data['server_id'] = result.serverId;
        data['code'] = result.code;
        // Do not display raw server text or store transport errors with credentials.
        if (result.accepted) {
          await store.write('$key.receipt.${data['id']}', jsonEncode(data));
          await store.delete(key);
        } else {
          await store.write(key, jsonEncode(data));
        }
        return result;
      });
}
