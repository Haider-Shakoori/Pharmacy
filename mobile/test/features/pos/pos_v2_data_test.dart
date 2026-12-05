import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/pos/data/held_sale_repository.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_catalog_repository.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:businessos_pharmacy/features/pos/domain/pos_payment_plan.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  late PharmacyDatabase db;
  setUp(() => db = PharmacyDatabase(NativeDatabase.memory()));
  tearDown(() async => db.close());

  test('cash received and split plans calculate exact cash change', () {
    final total = FixedDecimal.parse('1102');
    final cash = PosPaymentPlan.calculate(
      tender: PosTender.cash,
      total: total,
      cash: '1200',
      bank: '0',
      mobile: '0',
    );
    expect(cash.change.compact, '98');
    final split = PosPaymentPlan.calculate(
      tender: PosTender.split,
      total: total,
      cash: '500',
      bank: '600',
      mobile: '100',
    );
    expect(split.change.compact, '98');
    expect(split.payments.map((p) => p.method), ['cash', 'bank', 'mobile']);
  });

  test(
    'payment rejects shortfalls, invalid amounts and noncash overpayment',
    () {
      PosPaymentPlan plan(PosTender type, String cash, String bank) =>
          PosPaymentPlan.calculate(
            tender: type,
            total: FixedDecimal.parse('100'),
            cash: cash,
            bank: bank,
            mobile: '',
          );
      expect(() => plan(PosTender.cash, '99', ''), throwsFormatException);
      expect(() => plan(PosTender.split, '-1', '101'), throwsFormatException);
      expect(() => plan(PosTender.bank, '', '101'), throwsFormatException);
      expect(() => plan(PosTender.cash, 'NaN', ''), throwsFormatException);
      expect(plan(PosTender.bank, '', '100').change.compact, '0');
    },
  );

  test('holds are cashier scoped, durable, and do not reserve stock or enqueue sales', () async {
    final a = HeldSaleRepository(db, 'cashier-a');
    final b = HeldSaleRepository(db, 'cashier-b');
    const line = OfflinePosLineInput(
      medicineId: 'm1',
      quantity: '2',
      unitPrice: '12.5',
      discountAmount: '1',
    );
    await a.hold('main', [line], customerId: 'c1');
    final held = (await HeldSaleRepository(db, 'cashier-a').list()).single;
    expect(held.location, 'main');
    expect(held.customerId, 'c1');
    expect(held.lines.single.quantity, '2');
    expect(held.lines.single.discountAmount, '1');
    expect(await b.list(), isEmpty);
    await expectLater(b.remove(held.key), throwsFormatException);
    for (final table in [
      'local_sales',
      'local_sale_payments',
      'sync_outbox_entries',
    ]) {
      final row = await db
          .customSelect('SELECT COUNT(*) AS n FROM $table')
          .getSingle();
      expect(row.read<int>('n'), 0);
    }
    expect(await a.remove(held.key), isTrue);
    expect(await a.remove(held.key), isFalse);
    expect(await a.list(), isEmpty);
  });

  test('barcode pull survives legacy snapshots and is searchable; FEFO excludes expired batches', () async {
    final sync = MobileSyncRepository(db);
    Future<void> pull(Map<String, dynamic> data, String cursor) =>
        sync.applyPullPage(
          SyncPullPage(
            stream: 'medicines',
            nextCursor: cursor,
            hasMore: false,
            data: [data],
          ),
        );
    final medicine = <String, dynamic>{
      'id': 'm1',
      'brand_name': 'Example',
      'is_active': true,
      'is_deleted': false,
      'server_updated_at': '2026-12-04T00:00:00Z',
    };
    await pull({...medicine, 'barcode': '0123456789012'}, 'a');
    await pull({...medicine, 'brand_name': 'Example updated'}, 'b');
    await db.customStatement("""
      INSERT INTO local_inventory_batches (id, medicine_id, stock_location_id, batch_number, expires_at, available_quantity, sale_price, server_created_at)
      VALUES ('expired', 'm1', 'main', 'EXPIRED', 1, '9', '100', 1),
        ('later', 'm1', 'main', 'SECOND', 4102444800, '3', '20', 2),
        ('earlier', 'm1', 'main', 'FIRST', 4102444800, '2', '10', 1)
      """);
    final catalog = OfflinePosCatalogRepository(db);
    final result = (await catalog.search(
      stockLocationId: 'main',
      query: '0123456789012',
    )).single;
    expect(result.brandName, 'Example updated');
    expect(result.availableQuantity.compact, '5');
    expect(result.salePrice.compact, '10');
    expect(result.batches.map((b) => b.number), ['FIRST', 'SECOND']);
    expect(
      await catalog.search(stockLocationId: 'main', lowStockThreshold: 4),
      isEmpty,
    );
    expect(
      await catalog.search(stockLocationId: 'main', lowStockThreshold: 5),
      hasLength(1),
    );
    await pull({...medicine, 'barcode': null}, 'c');
    expect(
      await catalog.search(stockLocationId: 'main', query: '0123456789012'),
      isEmpty,
    );
  });

  test(
    'v3 migration adds nullable barcode without losing existing medicine',
    () async {
      await db.close();
      final old = PharmacyDatabase(
        NativeDatabase.memory(
          setup: (raw) {
            raw.execute("""
        CREATE TABLE local_medicines (
          id TEXT PRIMARY KEY NOT NULL, medicine_code TEXT,
          brand_name TEXT NOT NULL, generic_name TEXT, sale_unit TEXT NOT NULL,
          is_active INTEGER NOT NULL, is_deleted INTEGER NOT NULL,
          server_updated_at INTEGER
        );
        INSERT INTO local_medicines VALUES ('old', 'CODE', 'Preserved', NULL, 'box', 1, 0, NULL);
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
        PRAGMA user_version = 3;
        """);
          },
        ),
      );
      db = old;
      final row = await old
          .customSelect('SELECT brand_name, barcode FROM local_medicines')
          .getSingle();
      expect(row.read<String>('brand_name'), 'Preserved');
      expect(row.readNullable<String>('barcode'), isNull);
      final sale = await old.select(old.localSales).getSingle();
      expect(sale.localId, 'existing-sale');
      expect(sale.syncState, 'rejected');
      expect(sale.total, '25.0000');
      expect(sale.prescriptionReference, isNull);
      expect(
        (await old.select(old.localMedicines).getSingle()).prescriptionRequired,
        isNull,
      );
    },
  );
  test(
    'frequent filter ranks only completed local sales in selected location',
    () async {
      for (final id in ['a', 'b', 'c']) {
        await db.customStatement(
          'INSERT INTO local_medicines (prescription_required, id, brand_name) VALUES (0, ?, ?)',
          [id, id],
        );
        await db.customStatement(
          "INSERT INTO local_inventory_batches (id, medicine_id, stock_location_id, batch_number, available_quantity, sale_price) VALUES (?, ?, 'main', 'LOT', '10', '1')",
          ['batch-$id', id],
        );
      }
      for (final (id, loc, status, medicine) in [
        ('s1', 'main', 'completed', 'b'),
        ('s2', 'main', 'completed', 'b'),
        ('s3', 'main', 'completed', 'a'),
        ('s4', 'other', 'completed', 'c'),
        ('s5', 'main', 'draft', 'c'),
      ]) {
        await db.customStatement(
          "INSERT INTO local_sales (local_id, stock_location_id, business_date, status, created_at, updated_at) VALUES (?, ?, '2026-12-04', ?, 1, 1)",
          [id, loc, status],
        );
        await db.customStatement(
          "INSERT INTO local_sale_lines (local_id, sale_local_id, medicine_id, quantity, unit_price, line_total) VALUES (?, ?, ?, '1', '1', '1')",
          ['line-$id', id, medicine],
        );
      }
      final found = await OfflinePosCatalogRepository(db)
          .search(stockLocationId: 'main', frequent: true);
      expect(found.map((item) => item.medicineId), ['b', 'a']);
    },
  );
}
