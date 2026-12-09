import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/branch_operation_mutex.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_catalog_repository.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_checkout_service.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:cryptography/cryptography.dart';
import 'package:drift/drift.dart';

typedef ScopedPull = Future<SyncPullPage> Function(
  MobileRegistration registration,
  VerifiedMobileBranchGrant grant,
  String stream,
  String? cursor,
);
typedef ScopedPush = Future<List<SyncPushResult>> Function(
  MobileRegistration registration,
  VerifiedMobileBranchGrant grant,
  String branch,
  List<SyncOutboxEvent> events,
);

/// Isolated staged POS transaction boundary. All writes are restricted to the
/// selected grant's database; no tenant-wide providers are used.
class MobileBranchPosWorkspace {
  MobileBranchPosWorkspace({
    required this.grants,
    required this.registrations,
    required this.store,
    required this.pull,
    required this.push,
    PharmacyDatabase Function(LocalDatabaseScope)? openDatabase,
  }) : openDatabase = openDatabase ?? PharmacyDatabase.forScope;

  factory MobileBranchPosWorkspace.cloud({
    required MobileBranchGrantStore grants,
    required MobileRegistrationRepository registrations,
    required SecureStore store,
    required HttpMobileSyncTransport transport,
  }) => MobileBranchPosWorkspace(
    grants: grants,
    registrations: registrations,
    store: store,
    pull: (registration, grant, stream, cursor) => transport.pullBranchPreview(
      registration: registration,
      scope: grant.scope,
      stream: stream,
      cursor: cursor,
    ),
    push: (registration, grant, branch, events) => transport.pushBranchSales(
      registration: registration,
      scope: grant.scope,
      branchId: branch,
      events: events,
    ),
  );

  final MobileBranchGrantStore grants;
  final MobileRegistrationRepository registrations;
  final SecureStore store;
  final ScopedPull pull;
  final ScopedPush push;
  final PharmacyDatabase Function(LocalDatabaseScope) openDatabase;
  static const _snapshot = 'branch.pos.snapshot.v1';
  static const _origin = 'branch.pos.origin.v1';

  Future<T> _exclusive<T>(Future<T> Function() fn) =>
      BranchOperationMutex.run(fn);

  Future<MobileRegistration> _registration(
    VerifiedMobileBranchGrant grant,
  ) async {
    final value = await registrations.load();
    if (value == null ||
        !value.releasedProtocol ||
        !grant.scope.matches(value) ||
        !grant.scope.hasCurrentPermissions(value) ||
        value.deviceId != grant.deviceId ||
        !grant.scope.permissions.contains('pos.sell')) {
      throw const MobileSyncException(
        'Current released POS authority is unavailable.',
      );
    }
    return value;
  }

  Future<VerifiedMobileBranchGrant> _current(
    VerifiedMobileBranchGrant original,
  ) async {
    final current = await grants.authorize();
    if (current.scope.tenantId != original.scope.tenantId ||
        current.scope.userId != original.scope.userId ||
        current.scope.activationId != original.scope.activationId ||
        current.deviceId != original.deviceId ||
        current.scope.revision != original.scope.revision ||
        current.issuedAt != original.issuedAt) {
      throw const MobileSyncException(
        'Branch authority changed; retain pending sales.',
      );
    }
    await _registration(current);
    return current;
  }

  Future<T> _withBranch<T>(
    String branch,
    Future<T> Function(
      PharmacyDatabase,
      LocalDatabaseScope,
      VerifiedMobileBranchGrant,
      MobileRegistration,
    )
    fn,
  ) => _exclusive(() async {
    final grant = await grants.authorize();
    final registration = await _registration(grant);
    final scope = await grant.databaseScope(branch);
    final db = openDatabase(scope);
    try {
      return await fn(db, scope, grant, registration);
    } finally {
      await db.close();
    }
  });

  // A secure journal of namespaces that may have unacknowledged transactions.
  // Write before checkout. Never silently clear an inaccessible prior revision.
  Future<String> _journalKey(VerifiedMobileBranchGrant grant) async {
    final hash = await Sha256().hash(
      utf8.encode(
        jsonEncode([
          'branch-pending-v1',
          grant.scope.tenantId,
          grant.scope.userId,
        ]),
      ),
    );
    return 'pharmacy.branch.pending.${base64UrlEncode(hash.bytes)}';
  }

  Future<String> _transferKey(VerifiedMobileBranchGrant grant) async {
    final digest = await Sha256().hash(
      utf8.encode(
        jsonEncode([
          'branch-transfer-v1',
          grant.scope.tenantId,
          grant.scope.userId,
        ]),
      ),
    );
    return 'pharmacy.branch.transfer.${base64UrlEncode(digest.bytes)}';
  }

  Future<String> _commandKey(VerifiedMobileBranchGrant grant) async {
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

  Future<String> _stockEpoch(VerifiedMobileBranchGrant grant) async =>
      '${await store.read('${await _transferKey(grant)}.stock_epoch') ?? 'initial'}:'
      '${await store.read('${await _commandKey(grant)}.stock_epoch') ?? 'initial'}';

  Future<void> _assertNoTransfer(VerifiedMobileBranchGrant grant) async {
    if (await store.read(await _transferKey(grant)) != null ||
        await store.read(await _commandKey(grant)) != null) {
      throw const MobileSyncException(
        'Resolve the original pending transfer before selling or refreshing stock.',
      );
    }
  }

  Future<Set<String>> _journal(VerifiedMobileBranchGrant grant) async {
    final raw = await store.read(await _journalKey(grant));
    if (raw == null) return {};
    final data = jsonDecode(raw);
    if (data is! List ||
        data.any(
          (x) =>
              x is! String ||
              !RegExp(r'^businessos_pharmacy_branch~[a-f0-9]{64}$').hasMatch(x),
        )) {
      throw const MobileSyncException('Branch pending journal is invalid.');
    }
    return data.cast<String>().toSet();
  }

  Future<void> _setDirty(
    VerifiedMobileBranchGrant grant,
    LocalDatabaseScope scope,
    bool dirty,
  ) async {
    final entries = await _journal(grant);
    if (dirty) {
      entries.add(scope.databaseName);
    } else {
      entries.remove(scope.databaseName);
    }
    await store.write(
      await _journalKey(grant),
      jsonEncode(entries.toList()..sort()),
    );
  }

  Future<void> _legacyClear(VerifiedMobileBranchGrant grant) async {
    final legacy = openDatabase(
      LocalDatabaseScope.forTenant(grant.scope.tenantId),
    );
    try {
      final status = await MobileSyncRepository(legacy).status();
      if (status.pending != 0 || status.rejected != 0) {
        throw const MobileSyncException(
          'Existing tenant transactions require reconciliation before branch sales.',
        );
      }
    } finally {
      await legacy.close();
    }
  }

  Future<void> _snapshotReady(
    PharmacyDatabase db,
    VerifiedMobileBranchGrant grant,
  ) async {
    final row = await db
        .customSelect(
          'SELECT value FROM app_metadata WHERE key=?',
          variables: [Variable<String>(_snapshot)],
        )
        .getSingleOrNull();
    await _assertNoTransfer(grant);
    if (row?.read<String>('value') !=
        jsonEncode([grant.scope.revision, await _stockEpoch(grant)])) {
      throw const MobileSyncException(
        'Synchronize branch stock before selling.',
      );
    }
  }

  Future<void> prepare(String branch) => _withBranch(branch, (
    db,
    scope,
    grant,
    registration,
  ) async {
    await _legacyClear(grant);
    await _assertNoTransfer(grant);
    final stockEpoch = await _stockEpoch(grant);
    final repo = MobileSyncRepository(db);
    final status = await repo.status();
    if (status.pending != 0 || status.rejected != 0) {
      throw const MobileSyncException(
        'Synchronize or reconcile branch sales before replacing stock.',
      );
    }
    final pages = <SyncPullPage>[];
    final locations = grant.scope.locationsFor(branch);
    for (final stream in ['medicines', 'stock_locations', 'inventory']) {
      String? cursor;
      final records = <Map<String, dynamic>>[];
      final seen = <String>{};
      var complete = false;
      for (var i = 0; i < 200; i++) {
        await _current(grant);
        final page = await pull(registration, grant, stream, cursor);
        if (page.stream != stream ||
            page.data.length > 250 ||
            (page.data.isNotEmpty && page.nextCursor == null) ||
            (page.hasMore && page.nextCursor == cursor)) {
          throw const MobileSyncException('Invalid branch snapshot page.');
        }
        grant.scope.assertPage(stream, page.data);
        for (final row in page.data) {
          if (!seen.add(row['id'] as String)) {
            throw const MobileSyncException(
              'Duplicate branch snapshot record.',
            );
          }
          if (stream == 'medicines' ||
              (stream == 'stock_locations' && locations.contains(row['id'])) ||
              (stream == 'inventory' &&
                  locations.contains(row['stock_location_id']))) {
            records.add(row);
          }
        }
        cursor = page.nextCursor;
        if (!page.hasMore) {
          complete = true;
          break;
        }
      }
      if (!complete) {
        throw const MobileSyncException(
          'Branch snapshot exceeded safety limit.',
        );
      }
      pages.add(
        SyncPullPage(
          stream: stream,
          data: records,
          nextCursor: cursor,
          hasMore: false,
        ),
      );
    }
    await db.transaction(() async {
      await _current(grant);
      await _assertNoTransfer(grant);
      if (stockEpoch != await _stockEpoch(grant)) {
        throw const MobileSyncException('Stock changed during refresh.');
      }
      final latest = await repo.status();
      if (latest.pending != 0 || latest.rejected != 0) {
        throw const MobileSyncException(
          'Branch transactions changed during refresh.',
        );
      }
      // Preserve all sales/allocations. Hide omitted or moved catalog rows;
      // only a complete, validated new snapshot can make stock sellable.
      for (final table in [
        'local_medicines',
        'local_stock_locations',
        'local_inventory_batches',
      ]) {
        await db.customStatement('UPDATE $table SET is_deleted=1');
      }
      for (final page in pages) {
        await repo.applyPullPage(page);
      }
      await db.customStatement(
        'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',
        [
          _snapshot,
          jsonEncode([grant.scope.revision, stockEpoch]),
          DateTime.now().millisecondsSinceEpoch ~/ 1000,
        ],
      );
      await db.customStatement(
        'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',
        [
          _origin,
          jsonEncode({
            'tenant': grant.scope.tenantId,
            'user': grant.scope.userId,
            'activation': grant.scope.activationId,
            'device': grant.deviceId,
            'branch': branch,
            'revision': grant.scope.revision,
          }),
          DateTime.now().millisecondsSinceEpoch ~/ 1000,
        ],
      );
      await _current(grant);
    });
    await _setDirty(grant, scope, false);
  });

  Future<List<OfflinePosCatalogItem>> catalog(
    String branch,
    String location,
    String query,
  ) => _withBranch(branch, (db, scope, grant, registration) async {
    if (!grant.scope.locationsFor(branch).contains(location)) {
      throw const MobileSyncException(
        'Stock location is outside selected branch.',
      );
    }
    await _snapshotReady(db, grant);
    final rows = await OfflinePosCatalogRepository(db)
        .search(stockLocationId: location, query: query);
    await _current(grant);
    return rows;
  });

  Future<OfflinePosCheckoutResult> checkout(
    String branch,
    OfflinePosCheckoutRequest request,
  ) => _withBranch(branch, (db, scope, grant, registration) async {
    if (request.walkInTotal != null &&
        (!registration.canStageBranchWalkInAdjustment ||
            !grant.scope.permissions.contains('pos.price_override'))) {
      throw const MobileSyncException(
        'Branch walk-in adjustment is not yet authorized.',
      );
    }
    final locations = grant.scope.locationsFor(branch);
    if (request.cashierUserId != grant.scope.userId ||
        !locations.contains(request.stockLocationId) ||
        request.allowCredit ||
        request.customerId != null ||
        request.payments.any((p) => p.method != 'cash')) {
      throw const MobileSyncException(
        'Only authorized branch cash sales are staged.',
      );
    }
    await _legacyClear(grant);
    final unresolved = await _journal(grant);
    if (unresolved.any((name) => name != scope.databaseName)) {
      throw const MobileSyncException(
        'Another branch or prior scope has unresolved transactions. Original records retained.',
      );
    }
    await _snapshotReady(db, grant);
    await _setDirty(grant, scope, true);
    return db.transaction(() async {
      await _current(grant);
      await _snapshotReady(db, grant);
      final status = await MobileSyncRepository(db).status();
      if (status.rejected != 0) {
        throw const MobileSyncException('Resolve rejected sales first.');
      }
      final result =
          await OfflinePosCheckoutService(
            db,
            authorizeSyncedWalkInAdjustment: () async {
              final current = await _current(grant);
              final session = await _registration(current);
              return session.canStageBranchWalkInAdjustment &&
                  current.scope.permissions.contains('pos.price_override');
            },
            authorizeTransaction: () async {
              await _current(grant);
            },
          ).checkout(
            OfflinePosCheckoutRequest(
              stockLocationId: request.stockLocationId,
              cashierUserId: grant.scope.userId,
              permissions: grant.scope.permissions,
              lines: request.lines,
              payments: request.payments,
              businessDate: request.businessDate,
              prescriptionReference: request.prescriptionReference,
              walkInTotal: request.walkInTotal,
            ),
          );
      final current = await _current(grant);
      if (request.walkInTotal != null &&
          !(await _registration(current)).canStageBranchWalkInAdjustment) {
        throw const MobileSyncException('Adjustment authority changed.');
      }
      await _snapshotReady(db, grant);
      return result;
    });
  });

  /// Reconcile original eligible cash sales without copying them to a new
  /// database, re-keying them, or touching unrelated events. Old receipts and
  /// rejected records remain in their original storage.
  Future<int> reconcileRetainedSales(
    String branch, {
    int maxBatches = 20,
  }) => _withBranch(branch, (db, scope, grant, registration) async {
    final names = await _journal(grant);
    final locations = grant.scope.locationsFor(branch);
    var accepted = 0;
    await db.customStatement('DELETE FROM app_metadata WHERE key=?', [
      _snapshot,
    ]);
    final legacy = LocalDatabaseScope.forTenant(grant.scope.tenantId);
    final targets = [
      legacy,
      ...names
          .where((name) => name != scope.databaseName)
          .map(LocalDatabaseScope.retainedBranchNamespace),
    ];
    for (final target in targets) {
      await _current(grant);
      final original = openDatabase(target);
      try {
        if (target.databaseName != legacy.databaseName) {
          final row = await original
              .customSelect(
                'SELECT value FROM app_metadata WHERE key=?',
                variables: [Variable<String>(_origin)],
              )
              .getSingleOrNull();
          if (row == null) continue;
          final data = jsonDecode(row.read<String>('value'));
          if (data is! Map<String, dynamic> ||
              data['tenant'] != grant.scope.tenantId ||
              data['user'] != grant.scope.userId ||
              data['device'] != grant.deviceId ||
              data['activation'] != grant.scope.activationId ||
              data['branch'] != branch ||
              data['revision'] is! String) {
            continue;
          }
          final expected = await LocalDatabaseScope.forBranch(
            tenantId: grant.scope.tenantId,
            userId: grant.scope.userId,
            activationId: grant.scope.activationId,
            deviceId: grant.deviceId,
            branchId: branch,
            revision: data['revision'] as String,
          );
          if (expected.databaseName != target.databaseName) continue;
        }
        final repo = MobileSyncRepository(original);
        for (var i = 0; i < maxBatches; i++) {
          await _current(grant);
          final events = await _eligibleRetained(original, grant, locations);
          if (events.isEmpty) break;
          await repo.markSending(events);
          try {
            final results = await push(registration, grant, branch, events);
            final byKey = {for (final r in results) r.idempotencyKey: r};
            if (results.length != events.length ||
                byKey.length != events.length ||
                events.any((e) => !byKey.containsKey(e.idempotencyKey)) ||
                results.any(
                  (r) =>
                      r.accepted && (r.serverId == null || r.serverId!.isEmpty),
                )) {
              throw const MobileSyncException(
                'Invalid retained-sale acknowledgement.',
              );
            }
            final count = await original.transaction(() async {
              await _current(grant);
              var count = 0;
              for (final event in events) {
                final result = byKey[event.idempotencyKey]!;
                if (result.accepted) {
                  await repo.acknowledge(event, result);
                  count++;
                } else {
                  await repo.reject(event, result);
                }
              }
              await _current(grant);
              return count;
            });
            accepted += count;
          } catch (_) {
            await repo.retryTransportFailure(
              events,
              'Retained sale confirmation unavailable; original key preserved.',
            );
            rethrow;
          }
        }
        final status = await repo.status();
        await _current(grant);
        if (target.databaseName != legacy.databaseName &&
            status.pending == 0 &&
            status.rejected == 0) {
          await _setDirty(grant, target, false);
        }
      } finally {
        await original.close();
      }
    }
    // The selected cache may have been populated before a retained sale
    // posted. Require a complete new stock snapshot before another sale.
    if (accepted > 0) {
      await db.customStatement('DELETE FROM app_metadata WHERE key=?', [
        _snapshot,
      ]);
    }
    return accepted;
  });

  Future<List<SyncOutboxEvent>> _eligibleRetained(
    PharmacyDatabase db,
    VerifiedMobileBranchGrant grant,
    Set<String> locations,
  ) async {
    final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;
    // Do not alter sending leases for unrelated users or event types.
    final marks = List.filled(locations.length, '?').join(',');
    final where =
        """event_type='sale.completed' AND
      CASE WHEN json_valid(payload_json) THEN
        CAST(json_extract(payload_json,'\$.cashier_user_id') AS TEXT)=?
        AND json_extract(payload_json,'\$.stock_location_id') IN ($marks)
        AND json_extract(payload_json,'\$.idempotency_key')=idempotency_key
      ELSE 0 END""";
    final args = <Object?>[grant.scope.userId, ...locations];
    return db.transaction(() async {
      await db.customStatement(
        "UPDATE sync_outbox_entries SET status='retry',next_attempt_at=NULL,updated_at=? WHERE status='sending' AND updated_at<=? AND $where",
        [now, now - 300, ...args],
      );
      final rows = await db
          .customSelect(
            "SELECT idempotency_key,aggregate_id,event_type,payload_json FROM sync_outbox_entries WHERE status IN ('pending','retry') AND (next_attempt_at IS NULL OR next_attempt_at<=?) AND $where ORDER BY created_at,idempotency_key LIMIT 25",
            variables: [
              Variable<int>(now),
              Variable<String>(grant.scope.userId),
              ...locations.map(Variable<String>.new),
            ],
          )
          .get();
      return rows
          .map(
            (row) => SyncOutboxEvent.fromRow(
              idempotencyKey: row.read<String>('idempotency_key'),
              aggregateId: row.read<String>('aggregate_id'),
              eventType: row.read<String>('event_type'),
              payloadJson: row.read<String>('payload_json'),
            ),
          )
          .toList();
    });
  }

  Future<SyncStatusSnapshot> syncSales(
    String branch, {
    int maxBatches = 20,
  }) => _withBranch(branch, (db, scope, grant, registration) async {
    final repo = MobileSyncRepository(db);
    final locations = grant.scope.locationsFor(branch);
    for (var i = 0; i < maxBatches; i++) {
      await _current(grant);
      final events = await repo.pendingOutbox();
      if (events.isEmpty) break;
      if (events.any(
        (event) =>
            event.eventType != 'sale.completed' ||
            event.payload['cashier_user_id'].toString() != grant.scope.userId ||
            event.payload['idempotency_key'] != event.idempotencyKey ||
            !locations.contains(event.payload['stock_location_id']),
      )) {
        throw const MobileSyncException(
          'Unrecognized or foreign pending sale; original transaction retained.',
        );
      }
      await _setDirty(grant, scope, true);
      await repo.markSending(events);
      try {
        final results = await push(registration, grant, branch, events);
        final byKey = {for (final r in results) r.idempotencyKey: r};
        if (results.length != events.length ||
            byKey.length != events.length ||
            events.any((e) => !byKey.containsKey(e.idempotencyKey)) ||
            results.any(
              (r) => r.accepted && (r.serverId == null || r.serverId!.isEmpty),
            )) {
          throw const MobileSyncException(
            'Invalid branch sale acknowledgement.',
          );
        }
        await db.transaction(() async {
          await _current(grant);
          for (final event in events) {
            final result = byKey[event.idempotencyKey]!;
            if (result.accepted) {
              await repo.acknowledge(event, result);
            } else {
              await repo.reject(event, result);
            }
          }
          await _current(grant);
        });
      } catch (_) {
        await repo.retryTransportFailure(
          events,
          'Branch sale confirmation unavailable; retain original key.',
        );
        rethrow;
      }
    }
    final status = await repo.status();
    await _current(grant);
    await _setDirty(grant, scope, status.pending != 0 || status.rejected != 0);
    return status;
  });
}
