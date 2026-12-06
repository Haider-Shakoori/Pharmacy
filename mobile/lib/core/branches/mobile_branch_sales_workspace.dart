import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_read_workspace.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_checkout_service.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_catalog_repository.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:drift/drift.dart';

/// Rehearsal-only branch POS adapter. Never exposes a raw DB to legacy screens.
/// The server remains authoritative on stock, closings and payment acceptance.
class MobileBranchSalesWorkspace {
  MobileBranchSalesWorkspace({
    required this.grants,
    required this.registrations,
    required this.storage,
    required this.transport,
    BranchDatabaseOpener? openDatabase,
  }) : _open = openDatabase ?? PharmacyDatabase.forScope;

  final MobileBranchGrantStore grants;
  final MobileRegistrationRepository registrations;
  final SecureStore storage;
  final HttpMobileSyncTransport transport;
  final BranchDatabaseOpener _open;
  static bool _busy = false;

  Future<T> _exclusive<T>(Future<T> Function() fn) async {
    if (_busy)
      throw const MobileSyncException('Branch sales operation in progress.');
    _busy = true;
    try {
      return await fn();
    } finally {
      _busy = false;
    }
  }

  Future<VerifiedMobileBranchGrant> _grant(String branch) async {
    final g = await grants.authorize();
    if (!g.scope.permissions.contains('pos.sell')) {
      throw const MobileSyncException('Branch sale permission denied.');
    }
    await g.databaseScope(branch);
    await _registration(g);
    return g;
  }

  Future<MobileRegistration> _registration(VerifiedMobileBranchGrant g) async {
    final r = await registrations.load();
    if (r == null ||
        !r.releasedProtocol ||
        !g.scope.matches(r) ||
        !g.scope.hasCurrentPermissions(r) ||
        r.deviceId != g.deviceId ||
        r.branchAuthority?['token'] != g.token) {
      throw const MobileSyncException('Branch sales session changed.');
    }
    return r;
  }

  Future<void> _same(VerifiedMobileBranchGrant g, String branch) async {
    final current = await _grant(branch);
    if (current.token != g.token ||
        current.scope.revision != g.scope.revision) {
      throw const MobileSyncException('Branch sales authority changed.');
    }
  }

  Future<LocalDatabaseScope> _scope(
    VerifiedMobileBranchGrant g,
    String branch,
    String revision,
  ) => LocalDatabaseScope.forBranch(
    tenantId: g.scope.tenantId,
    userId: g.scope.userId,
    activationId: g.scope.activationId,
    deviceId: g.deviceId,
    branchId: branch,
    revision: revision,
  );

  /// Durable index written before opening a branch database. A scope revision
  /// change never erases, renames, or silently rekeys a queued transaction.
  Future<List<String>> _revisions(
    VerifiedMobileBranchGrant g,
    String branch,
  ) async {
    final index = await _scope(g, branch, List.filled(64, '0').join());
    final key = 'pharmacy.branch.history.v1.${index.storageKey}';
    final raw = await storage.read(key);
    final decoded = raw == null ? <dynamic>[] : jsonDecode(raw);
    if (decoded is! List ||
        decoded.length > 200 ||
        decoded.any(
          (v) => v is! String || !RegExp(r'^[a-f0-9]{64}$').hasMatch(v),
        ) ||
        decoded.toSet().length != decoded.length) {
      throw const MobileSyncException('Branch reconciliation index invalid.');
    }
    final revisions = decoded.cast<String>().toList();
    if (!revisions.contains(g.scope.revision)) {
      if (revisions.length == 200)
        throw const MobileSyncException('Branch reconciliation required.');
      revisions.add(g.scope.revision);
      await storage.write(key, jsonEncode(revisions));
    }
    return revisions;
  }

  bool _belongs(
    VerifiedMobileBranchGrant g,
    String branch,
    SyncOutboxEvent event,
  ) =>
      event.eventType == 'sale.completed' &&
      event.payload['idempotency_key'] == event.idempotencyKey &&
      event.payload['cashier_user_id'].toString() == g.scope.userId &&
      g.scope.locationsFor(branch).contains(event.payload['stock_location_id']);

  Future<List<SyncOutboxEvent>> _pending(
    PharmacyDatabase db,
    VerifiedMobileBranchGrant g,
    String branch,
  ) async {
    final locations = g.scope.locationsFor(branch).toList();
    final slots = List.filled(locations.length, '?').join(',');
    final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;
    final filter =
        "event_type='sale.completed' AND json_valid(payload_json) AND CAST(json_extract(payload_json,'\$.cashier_user_id') AS TEXT)=? AND json_extract(payload_json,'\$.stock_location_id') IN ($slots)";
    return db.transaction(() async {
      await db.customStatement(
        "UPDATE sync_outbox_entries SET status='retry',next_attempt_at=NULL,updated_at=? WHERE status='sending' AND updated_at<=? AND $filter",
        [now, now - 300, g.scope.userId, ...locations],
      );
      final rows = await db
          .customSelect(
            "SELECT idempotency_key,aggregate_id,event_type,payload_json FROM sync_outbox_entries WHERE status IN ('pending','retry') AND (next_attempt_at IS NULL OR next_attempt_at<=?) AND $filter ORDER BY created_at,idempotency_key LIMIT 25",
            variables: [
              Variable<int>(now),
              Variable<String>(g.scope.userId),
              for (final id in locations) Variable<String>(id),
            ],
          )
          .get();
      return rows
          .map(
            (r) => SyncOutboxEvent.fromRow(
              idempotencyKey: r.read<String>('idempotency_key'),
              aggregateId: r.read<String>('aggregate_id'),
              eventType: r.read<String>('event_type'),
              payloadJson: r.read<String>('payload_json'),
            ),
          )
          .where((e) => _belongs(g, branch, e))
          .toList();
    });
  }

  /// Explicit reconciliation, never automatic migration. Only original sales
  /// belonging to the current cashier and selected location are submitted.
  /// The original database is the acknowledgement target.
  Future<int> reconcile(String branch, {bool includeLegacy = false}) =>
      _exclusive(() async {
        final g = await _grant(branch);
        final revisions = await _revisions(g, branch);
        final scopes = <LocalDatabaseScope>[
          if (includeLegacy) LocalDatabaseScope.forTenant(g.scope.tenantId),
          for (final rev in revisions) await _scope(g, branch, rev),
        ];
        var acknowledged = 0;
        for (final scope in scopes) {
          await _same(g, branch);
          final db = _open(scope);
          try {
            final repo = MobileSyncRepository(db);
            final events = await _pending(db, g, branch);
            if (events.isEmpty) continue;
            await _same(g, branch);
            await repo.markSending(events);
            try {
              final results = await transport.pushBranchSales(
                registration: await _registration(g),
                scope: g.scope,
                branch: branch,
                events: events,
              );
              await _same(g, branch);
              final byKey = {for (final r in results) r.idempotencyKey: r};
              await db.transaction(() async {
                for (final e in events) {
                  final result = byKey[e.idempotencyKey]!;
                  if (result.accepted) {
                    await repo.acknowledge(e, result);
                    acknowledged++;
                  } else {
                    await repo.reject(e, result);
                  }
                }
                await _same(g, branch);
              });
            } catch (_) {
              await repo.retryTransportFailure(
                events,
                'Branch synchronization requires retry with the original transaction.',
              );
              rethrow;
            }
          } finally {
            await db.close();
          }
        }
        return acknowledged;
      });

  /// Snapshot pulls do not overwrite the outbox or local sales. A full
  /// successful page sequence is required before enabling the checkout adapter.
  Future<void> refreshStock(String branch) => _exclusive(() async {
    final g = await _grant(branch);
    await _revisions(g, branch);
    final data = <String, List<Map<String, dynamic>>>{};
    final locations = g.scope.locationsFor(branch);
    for (final stream in ['medicines', 'stock_locations', 'inventory']) {
      String? cursor;
      final ids = <String>{};
      final rows = <Map<String, dynamic>>[];
      for (var pageNumber = 0; ; pageNumber++) {
        if (pageNumber >= 200)
          throw const MobileSyncException(
            'Branch snapshot exceeded its bounded page count.',
          );
        await _same(g, branch);
        final page = await transport.pullBranchPreview(
          registration: await _registration(g),
          scope: g.scope,
          stream: stream,
          cursor: cursor,
        );
        for (final row in page.data) {
          if (!ids.add(row['id'] as String))
            throw const MobileSyncException('Duplicate snapshot row.');
          final belongs =
              stream == 'medicines' ||
              (stream == 'stock_locations'
                  ? row['branch_id'] == branch && locations.contains(row['id'])
                  : row['branch_id'] == branch &&
                        locations.contains(row['stock_location_id']));
          if (belongs) rows.add(row);
        }
        if (!page.hasMore) break;
        if (page.nextCursor == null || page.nextCursor == cursor)
          throw const MobileSyncException('Incomplete branch snapshot.');
        cursor = page.nextCursor;
      }
      data[stream] = rows;
    }
    final db = _open(await g.databaseScope(branch));
    try {
      await _same(g, branch);
      await db.transaction(() async {
        final repo = MobileSyncRepository(db);
        // Never delete historical business records. Mark cache rows missing
        // from a complete snapshot unavailable before reapplying current rows.
        for (final pair in [
          ('medicines', 'local_medicines'),
          ('stock_locations', 'local_stock_locations'),
          ('inventory', 'local_inventory_batches'),
        ]) {
          final rows = data[pair.$1]!;
          final seen = rows.map((r) => r['id'] as String).toSet();
          final old = await db.customSelect('SELECT id FROM ${pair.$2}').get();
          for (final row in old) {
            final id = row.read<String>('id');
            if (!seen.contains(id)) {
              await db.customStatement(
                'UPDATE ${pair.$2} SET is_deleted=1 WHERE id=?',
                [id],
              );
            }
          }
          // These are a full snapshot, not an incremental checkpoint.
          await repo.applyPullPage(
            SyncPullPage(
              stream: pair.$1,
              data: rows,
              nextCursor: null,
              hasMore: false,
            ),
          );
        }
        await _same(g, branch);
        await db.customStatement(
          'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',
          [
            'branch.pos.ready.v1',
            g.scope.revision,
            grants.clock().millisecondsSinceEpoch ~/ 1000,
          ],
        );
      });
    } finally {
      await db.close();
    }
  });

  Future<List<OfflinePosCatalogItem>> catalog(
    String branch,
    String location, {
    String query = '',
  }) => _exclusive(() async {
    final g = await _grant(branch);
    if (!g.scope.locationsFor(branch).contains(location)) {
      throw const MobileSyncException('Stock location outside branch.');
    }
    final db = _open(await g.databaseScope(branch));
    try {
      final rows = await OfflinePosCatalogRepository(db)
          .search(stockLocationId: location, query: query);
      await _same(g, branch);
      return rows;
    } finally {
      await db.close();
    }
  });

  /// Only original, cash-only branch POS is staged here. Unresolved legacy
  /// and prior-revision events block checkout rather than being abandoned.
  Future<OfflinePosCheckoutResult> checkout(
    String branch,
    OfflinePosCheckoutRequest request,
  ) => _exclusive(() async {
    final g = await _grant(branch);
    if (!g.scope.locationsFor(branch).contains(request.stockLocationId) ||
        request.cashierUserId != g.scope.userId ||
        request.customerId != null ||
        request.allowCredit ||
        request.payments.any((p) => p.method != 'cash')) {
      throw const MobileSyncException(
        'Only authorized cash checkout is available in this branch rehearsal.',
      );
    }
    final revisions = await _revisions(g, branch);
    final prior = <LocalDatabaseScope>[
      LocalDatabaseScope.forTenant(g.scope.tenantId),
      for (final rev in revisions)
        if (rev != g.scope.revision) await _scope(g, branch, rev),
    ];
    for (final scope in prior) {
      final old = _open(scope);
      try {
        final status = await MobileSyncRepository(old).status();
        if (status.pending > 0 || status.rejected > 0) {
          throw const MobileSyncException(
            'Resolve legacy or previous-scope transactions before new branch checkout.',
          );
        }
      } finally {
        await old.close();
      }
    }
    final db = _open(await g.databaseScope(branch));
    try {
      return await db.transaction(() async {
        final ready = await db
            .customSelect(
              "SELECT value, updated_at FROM app_metadata WHERE key='branch.pos.ready.v1'",
            )
            .getSingleOrNull();
        if (ready?.read<String>('value') != g.scope.revision ||
            ready == null ||
            grants.clock().millisecondsSinceEpoch ~/ 1000 -
                    ready.read<int>('updated_at') >=
                900 ||
            grants.clock().millisecondsSinceEpoch ~/ 1000 <
                ready.read<int>('updated_at'))
          throw const MobileSyncException(
            'Refresh branch stock before checkout.',
          );
        final location = await db
            .customSelect(
              "SELECT id FROM local_stock_locations WHERE id=? AND is_active=1 AND is_deleted=0",
              variables: [Variable<String>(request.stockLocationId)],
            )
            .getSingleOrNull();
        if (location == null)
          throw const MobileSyncException(
            'Refresh the authorized stock location.',
          );
        await _same(g, branch);
        final result =
            await OfflinePosCheckoutService(
              db,
              authorizeTransaction: () => _same(g, branch),
            ).checkout(
              OfflinePosCheckoutRequest(
                stockLocationId: request.stockLocationId,
                cashierUserId: g.scope.userId,
                permissions: g.scope.permissions,
                lines: request.lines,
                payments: request.payments,
                prescriptionReference: request.prescriptionReference,
              ),
            );
        await _same(g, branch);
        return result;
      });
    } finally {
      await db.close();
    }
  });
}
