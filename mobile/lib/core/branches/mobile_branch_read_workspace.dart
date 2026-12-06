import 'dart:convert';

import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:drift/drift.dart';

typedef BranchPageLoader = Future<SyncPullPage> Function(
  VerifiedMobileBranchGrant grant,
  String stream,
  String? cursor,
);
typedef BranchDatabaseOpener = PharmacyDatabase Function(
  LocalDatabaseScope scope,
);

/// Staged isolated read workspace. No operational POS/legacy providers use it.
/// The loader must authenticate to the registered cloud and validate the
/// scope-bound server cursor and response revision (e.g. pullBranchPreview).
class MobileBranchReadWorkspace {
  MobileBranchReadWorkspace({
    required this.grants,
    required this.loadPage,
    BranchDatabaseOpener? openDatabase,
  }) : _openDatabase = openDatabase ?? PharmacyDatabase.forScope;

  final MobileBranchGrantStore grants;
  final BranchPageLoader loadPage;
  final BranchDatabaseOpener _openDatabase;
  static bool _busy = false;
  static const streams = {
    'branches',
    'stock_locations',
    'inventory',
    'branch_transfers',
    'medicines',
    'sales',
  };

  Future<T> _exclusive<T>(Future<T> Function() action) async {
    if (_busy) throw const MobileSyncException('Branch workspace is busy.');
    _busy = true;
    try {
      return await action();
    } finally {
      _busy = false;
    }
  }

  Future<VerifiedMobileBranchGrant> _current(
    VerifiedMobileBranchGrant expected,
  ) async {
    final current = await grants.authorize();
    final a = expected.scope, b = current.scope;
    if (a.tenantId != b.tenantId ||
        a.userId != b.userId ||
        a.activationId != b.activationId ||
        a.revision != b.revision ||
        expected.deviceId != current.deviceId ||
        expected.issuedAt != current.issuedAt ||
        expected.token != current.token) {
      throw const MobileSyncException(
        'Branch authority changed. Refresh workspace.',
      );
    }
    return current;
  }

  void _stream(VerifiedMobileBranchGrant grant, String stream) {
    if (!streams.contains(stream)) {
      throw const MobileSyncException('Unsupported branch workspace stream.');
    }
    final permissions = grant.scope.permissions;
    final allowed = switch (stream) {
      'branches' || 'stock_locations' => true,
      'inventory' || 'medicines' => permissions.any(
        {
          'pos.sell',
          'inventory.manage',
          'medicines.manage',
          'purchases.manage',
        }.contains,
      ),
      'sales' => permissions.any(
        {
          'pos.sell',
          'returns.manage',
          'reports.view',
          'accounting.manage',
        }.contains,
      ),
      'branch_transfers' => permissions.any(
        {
          'transfers.request',
          'transfers.approve',
          'transfers.dispatch',
          'transfers.receive',
        }.contains,
      ),
      _ => false,
    };
    if (!allowed)
      throw const MobileSyncException('Branch stream permission denied.');
  }

  bool _belongs(
    VerifiedMobileBranchGrant grant,
    String branch,
    String stream,
    Map<String, dynamic> row,
  ) {
    final locations = grant.scope.locationsFor(branch);
    return switch (stream) {
      'branches' => row['id'] == branch,
      'stock_locations' =>
        row['branch_id'] == branch && locations.contains(row['id']),
      'inventory' =>
        row['branch_id'] == branch &&
            locations.contains(row['stock_location_id']),
      'medicines' => true,
      'sales' => locations.contains(row['stock_location_id']),
      'branch_transfers' =>
        locations.contains(row['source_location_id']) ||
            locations.contains(row['destination_location_id']),
      _ => false,
    };
  }

  Future<String?> _value(PharmacyDatabase db, String key) async =>
      (await db
              .customSelect(
                'SELECT value FROM app_metadata WHERE key = ?',
                variables: [Variable<String>(key)],
              )
              .getSingleOrNull())
          ?.read<String>('value');

  Future<void> _set(PharmacyDatabase db, String key, String value) =>
      db.customStatement(
        '''
        INSERT INTO app_metadata (key, value, updated_at)
        VALUES (?, ?, ?)
        ON CONFLICT(key) DO UPDATE SET value=excluded.value, updated_at=excluded.updated_at
      ''',
        [key, value, DateTime.now().millisecondsSinceEpoch ~/ 1000],
      );

  String _prefix(String stream) => 'branch-read-v1:$stream:';

  // A page and its checkpoint commit atomically, only into the selected
  // branch/user/device/revision database. Unselected authorized rows are
  // ignored; a server row outside the signed scope rejects the whole page.
  Future<bool> refreshPage(String branch, String stream) =>
      _exclusive(() async {
        final grant = await grants.authorize();
        _stream(grant, stream);
        final db = _openDatabase(await grant.databaseScope(branch));
        try {
          final prefix = _prefix(stream);
          final cursor = await _value(db, '${prefix}cursor');
          final page = await loadPage(grant, stream, cursor);
          if (page.stream != stream ||
              (page.data.isNotEmpty && page.nextCursor == null) ||
              (page.hasMore && page.nextCursor == cursor)) {
            throw const MobileSyncException('Invalid workspace checkpoint.');
          }
          grant.scope.assertPage(stream, page.data);
          final seen = <String>{};
          for (final row in page.data) {
            if (!seen.add(row['id'] as String)) {
              throw const MobileSyncException('Duplicate branch record.');
            }
          }
          await _current(grant);
          await db.transaction(() async {
            if (await _value(db, '${prefix}cursor') != cursor) {
              throw const MobileSyncException('Branch checkpoint changed.');
            }
            for (final row in page.data) {
              final key = '${prefix}row:${row['id']}';
              if (!_belongs(grant, branch, stream, row) ||
                  row['is_deleted'] == true) {
                await db.customStatement(
                  'DELETE FROM app_metadata WHERE key = ?',
                  [key],
                );
              } else {
                await _set(db, key, jsonEncode(row));
              }
            }
            if (page.nextCursor != null) {
              await _set(db, '${prefix}cursor', page.nextCursor!);
            }
            await _current(grant);
          });
          return page.hasMore;
        } finally {
          await db.close();
        }
      });

  Future<List<Map<String, dynamic>>> rows(
    String branch,
    String stream,
  ) => _exclusive(() async {
    final grant = await grants.authorize();
    _stream(grant, stream);
    final db = _openDatabase(await grant.databaseScope(branch));
    try {
      final prefix = '${_prefix(stream)}row:';
      final rows = await db
          .customSelect(
            'SELECT value FROM app_metadata WHERE substr(key,1,?)=? ORDER BY key',
            variables: [Variable<int>(prefix.length), Variable<String>(prefix)],
          )
          .get();
      final data = rows
          .map(
            (row) =>
                jsonDecode(row.read<String>('value')) as Map<String, dynamic>,
          )
          .toList();
      grant.scope.assertPage(stream, data);
      if (data.any((row) => !_belongs(grant, branch, stream, row))) {
        throw const MobileSyncException('Invalid isolated branch cache.');
      }
      await _current(grant);
      return data;
    } finally {
      await db.close();
    }
  });
}
