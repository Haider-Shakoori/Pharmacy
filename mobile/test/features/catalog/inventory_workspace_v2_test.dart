import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/catalog/data/inventory_workspace_repository.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  late PharmacyDatabase db;
  setUp(() => db = PharmacyDatabase(NativeDatabase.memory()));
  tearDown(() async => db.close());

  test('expiry values use exact acquisition costs, inclusive windows and location scope', () async {
    await db.customStatement(
      "INSERT INTO local_medicines (id,brand_name) VALUES ('m','Medicine')",
    );
    final now = DateTime(2026, 12, 4);
    final data = [
      ('a', 'main', -1, '2.5', '4', 'active'),
      ('b', 'main', 0, '1.25', '8', 'active'),
      ('c', 'main', 30, '3', '5', 'active'),
      ('d', 'main', 31, '2', '6', 'active'),
      ('e', 'main', 90, '1', '7', 'quarantined'),
      ('f', 'main', 91, '8', '9', 'active'),
      ('g', 'main', -5, '0', '10', 'active'),
      ('h', 'other', -1, '100', '5', 'active'),
    ];
    for (final (id, loc, days, qty, cost, status) in data) {
      final date = DateTime(now.year, now.month, now.day + days);
      await db.customStatement(
        """
        INSERT INTO local_inventory_batches (id,medicine_id,stock_location_id,batch_number,available_quantity,purchase_cost,status,expires_at)
        VALUES (?, 'm', ?, ?, ?, ?, ?, ?)
      """,
        [id, loc, id, qty, cost, status, date.millisecondsSinceEpoch ~/ 1000],
      );
    }
    final repo = InventoryWorkspaceRepository(db);
    final page = await repo.load(
      location: 'main',
      expiryOnly: true,
      now: now,
      pageSize: 2,
    );
    expect(page.expired.count, 1);
    expect(page.expired.value.compact, '10');
    expect(page.within30.count, 2);
    expect(page.within30.value.compact, '25');
    expect(page.within90.count, 4);
    expect(page.within90.value.compact, '44');
    expect(page.total, 5);
    expect(page.hasNext, isTrue);
    final filtered = await repo.load(
      location: 'main',
      expiryOnly: true,
      band: InventoryExpiryBand.within90,
      now: now,
      page: 1,
      pageSize: 2,
    );
    expect(filtered.rows.map((b) => b.id), ['d', 'e']);
    expect(filtered.hasNext, isFalse);
  });

  test(
    'location names sync, older updates ignored, empty locations shown',
    () async {
      final sync = MobileSyncRepository(db);
      Future<void> pull(String stamp, String name, String cursor) =>
          sync.applyPullPage(
            SyncPullPage(
              stream: 'stock_locations',
              nextCursor: cursor,
              hasMore: false,
              data: [
                {
                  'id': 'main',
                  'branch_id': 'branch',
                  'code': 'MAIN',
                  'name': name,
                  'kind': 'store',
                  'is_active': true,
                  'is_deleted': false,
                  'server_updated_at': stamp,
                },
              ],
            ),
          );
      await pull('2026-12-04T00:00:00Z', 'Main store', 'a');
      await pull('2026-12-03T00:00:00Z', 'Old name', 'b');
      final repo = InventoryWorkspaceRepository(db);
      expect(await repo.locationNames(), {'main': 'Main store'});
      expect((await repo.storage()).single.batches, 0);
      expect(await sync.checkpoint('stock_locations'), 'b');
      await expectLater(
        sync.applyPullPage(
          const SyncPullPage(
            stream: 'stock_locations',
            nextCursor: 'bad',
            hasMore: false,
            data: [
              {
                'id': 'bad',
                'branch_id': 'branch',
                'code': 'BAD',
                'is_active': true,
                'is_deleted': false,
                'server_updated_at': '2026-12-04T00:00:00Z',
              },
            ],
          ),
        ),
        throwsFormatException,
      );
      expect(await sync.checkpoint('stock_locations'), 'b');
    },
  );
}
