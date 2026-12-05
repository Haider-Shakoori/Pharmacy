import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/catalog/data/offline_catalog_browser.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_catalog_repository.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  late PharmacyDatabase db;
  setUp(() => db = PharmacyDatabase(NativeDatabase.memory()));
  tearDown(() async => db.close());

  test(
    'filters before pagination and uses exact sellable stock, price and expiry',
    () async {
      for (var i = 0; i < 35; i++) {
        await db.customStatement(
          'INSERT INTO local_medicines (id, brand_name, barcode) VALUES (?, ?, ?)',
          [
            'm$i',
            'Medicine ${i.toString().padLeft(2, '0')}',
            i == 34 ? null : 'code-$i',
          ],
        );
      }
      await db.customStatement(
        """
      INSERT INTO local_inventory_batches (id, medicine_id, stock_location_id, batch_number, available_quantity, sale_price, status, expires_at)
      VALUES ('a','m34','main','NEAR','1.1250','10','active',?),
        ('b','m34','main','FAR','2.1250','20','active',?),
        ('c','m34','main','OLD','50','1','active',?),
        ('d','m34','main','BLOCKED','70','5','quarantined',?),
        ('e','m34','other','OTHER','8','30','active',?)
      """,
        [
          DateTime(2026, 12, 20).millisecondsSinceEpoch ~/ 1000,
          DateTime(2027, 4, 1).millisecondsSinceEpoch ~/ 1000,
          DateTime(2026, 12, 1).millisecondsSinceEpoch ~/ 1000,
          DateTime(2026, 12, 15).millisecondsSinceEpoch ~/ 1000,
          DateTime(2027, 4, 1).millisecondsSinceEpoch ~/ 1000,
        ],
      );
      final repo = MedicineCatalogRepository(db);
      final page = await repo.load(
        filter: MedicineFilter.noBarcode,
        location: 'main',
        lowThreshold: 4,
        nearExpiryDays: 30,
        now: DateTime(2026, 12, 4),
        pageSize: 10,
      );
      expect(page.total, 35);
      expect(page.low, 35);
      expect(page.expiring, 1);
      expect(page.noBarcode, 1);
      expect(page.matching, 1);
      expect(page.hasNext, isFalse);
      final medicine = page.items.single;
      expect(medicine.id, 'm34');
      expect(medicine.available.compact, '3.25');
      expect(medicine.minPrice!.compact, '10');
      expect(medicine.maxPrice!.compact, '20');
      expect(medicine.batches, hasLength(4));
      expect(medicine.expiring, isTrue);
      expect(
        (await repo.load(
          lowThreshold: 4,
          nearExpiryDays: 30,
          page: 3,
          pageSize: 10,
        )).items,
        hasLength(5),
      );
    },
  );

  test(
    'literal search, zero inventory, and true barcode duplicate checks',
    () async {
      await db.customStatement("""
      INSERT INTO local_medicines (id, brand_name, medicine_code, barcode, generic_name, strength, dosage_form)
      VALUES ('a','Vitamin 5%','internal-code','012345','Vitamin','5mg','tablet'),
             ('b','Vitamin 50','012345',NULL,'Vitamin','50mg','tablet'),
             ('c','Other brand','other',NULL,'Generic',NULL,NULL)
      """);
      final repo = MedicineCatalogRepository(db);
      final result = await repo.load(
        search: '%',
        lowThreshold: 5,
        nearExpiryDays: 30,
      );
      expect(result.items.single.id, 'a');
      expect(result.items.single.available.isPositive, isFalse);
      expect(result.items.single.minPrice, isNull);
      expect(
        (await repo.load(
          search: '012345',
          lowThreshold: 5,
          nearExpiryDays: 30,
        )).items,
        hasLength(2),
      );
      final duplicates = await OfflineCatalogBrowser(db)
          .possibleDuplicateMedicineNames(
            brandName: 'Unrelated',
            barcode: '012345',
          );
      expect(duplicates, ['Vitamin 5%']);
      expect(
        await OfflineCatalogBrowser(db).possibleDuplicateMedicineNames(
          brandName: 'Unrelated',
          barcode: 'internal-code',
        ),
        isEmpty,
      );
    },
  );

  test(
    'metadata sync preserves omitted legacy values and honors explicit null',
    () async {
      final sync = MobileSyncRepository(db);
      final item = <String, dynamic>{
        'id': 'a',
        'brand_name': 'Medicine',
        'is_active': true,
        'is_deleted': false,
        'server_updated_at': '2026-12-04T00:00:00Z',
      };
      Future<void> pull(Map<String, dynamic> data, String cursor) =>
          sync.applyPullPage(
            SyncPullPage(
              stream: 'medicines',
              nextCursor: cursor,
              hasMore: false,
              data: [data],
            ),
          );
      await pull({
        ...item,
        'strength': '500mg',
        'dosage_form': 'tablet',
        'medicine_category_id': 'cat-a',
      }, 'one');
      await pull({...item, 'brand_name': 'Updated'}, 'two');
      final page = await MedicineCatalogRepository(db)
          .load(lowThreshold: 5, nearExpiryDays: 30);
      expect(page.items.single.strength, '500mg');
      expect(page.items.single.form, 'tablet');
      expect(
        (await db
                .customSelect(
                  'SELECT medicine_category_id FROM local_medicines',
                )
                .getSingle())
            .read<String>('medicine_category_id'),
        'cat-a',
      );
      await pull({...item, 'strength': null}, 'three');
      final row = await db
          .customSelect('SELECT strength, dosage_form FROM local_medicines')
          .getSingle();
      expect(row.readNullable<String>('strength'), isNull);
      expect(row.read<String>('dosage_form'), 'tablet');
    },
  );

  test('v4 upgrade preserves barcode and adds nullable metadata', () async {
    await db.close();
    db = PharmacyDatabase(
      NativeDatabase.memory(
        setup: (raw) {
          raw.execute("""
        CREATE TABLE local_medicines (
          id TEXT PRIMARY KEY NOT NULL, medicine_code TEXT, barcode TEXT,
          brand_name TEXT NOT NULL, generic_name TEXT, sale_unit TEXT NOT NULL,
          is_active INTEGER NOT NULL, is_deleted INTEGER NOT NULL, server_updated_at INTEGER
        );
        INSERT INTO local_medicines VALUES ('old','CODE','12345','Preserved',NULL,'box',1,0,NULL);
        CREATE TABLE local_sales (
          local_id TEXT PRIMARY KEY NOT NULL, server_id TEXT, customer_id TEXT,
          stock_location_id TEXT NOT NULL, business_date TEXT NOT NULL,
          currency TEXT NOT NULL DEFAULT 'AFN', status TEXT NOT NULL DEFAULT 'draft',
          sync_state TEXT NOT NULL DEFAULT 'local', subtotal TEXT NOT NULL DEFAULT '0',
          discount_amount TEXT NOT NULL DEFAULT '0', total TEXT NOT NULL DEFAULT '0',
          tendered_amount TEXT NOT NULL DEFAULT '0', change_amount TEXT NOT NULL DEFAULT '0',
          created_at INTEGER NOT NULL, updated_at INTEGER NOT NULL, completed_at INTEGER
        );
        INSERT INTO local_sales (local_id,stock_location_id,business_date,status,sync_state,total,created_at,updated_at)
          VALUES ('existing-sale','main','2026-12-01','completed','rejected','25.0000',1,1);
        PRAGMA user_version = 4;
        """);
        },
      ),
    );
    final row = await db
        .customSelect(
          'SELECT barcode, brand_name, strength, dosage_form, medicine_category_id FROM local_medicines',
        )
        .getSingle();
    expect(row.read<String>('barcode'), '12345');
    expect(row.read<String>('brand_name'), 'Preserved');
    expect(row.readNullable<String>('strength'), isNull);
    expect(row.readNullable<String>('dosage_form'), isNull);
    expect(row.readNullable<String>('medicine_category_id'), isNull);
    final sale = await db.select(db.localSales).getSingle();
    expect(sale.localId, 'existing-sale');
    expect(sale.syncState, 'rejected');
    expect(sale.total, '25.0000');
    expect(sale.prescriptionReference, isNull);
    expect(
      (await db.select(db.localMedicines).getSingle()).prescriptionRequired,
      isNull,
    );
  });
}
