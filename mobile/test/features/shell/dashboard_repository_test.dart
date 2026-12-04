import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/features/shell/data/dashboard_repository.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

MobileRegistration user(List<String> permissions) => MobileRegistration(
  tenantId: 'tenant-1',
  tenantName: 'Test pharmacy',
  activationId: 'activation',
  accessToken: 'test-token',
  accessExpiresAt: DateTime(2030),
  leaseToken: 'test-lease',
  leaseExpiresAt: DateTime(2030),
  userId: 'user-1',
  userName: 'Test user',
  userEmail: 'test@example.invalid',
  permissions: permissions,
  lowStockThreshold: 5,
  nearExpiryDays: 90,
);

void main() {
  late PharmacyDatabase db;
  final now = DateTime(2026, 12, 4, 12);
  setUp(() async {
    db = PharmacyDatabase(NativeDatabase.memory());
    await db.customStatement("""
      INSERT INTO local_medicines (id, brand_name) VALUES ('m1', 'Test medicine')
      """);
    await db.customStatement(
      """
      INSERT INTO local_inventory_batches (id, medicine_id, stock_location_id, batch_number, expires_at, available_quantity)
      VALUES ('b1', 'm1', 'main', 'LOT1', ?, '3.0000')
      """,
      [DateTime(2027, 1, 2).millisecondsSinceEpoch ~/ 1000],
    );
    for (final sale in [
      ('a', '2026-11-27', '100.0000', 'completed'),
      ('b', '2026-11-28', '12.5000', 'completed'),
      ('c', '2026-12-04', '150.0000', 'completed'),
      ('d', '2026-12-04', '500.0000', 'draft'),
    ]) {
      await db.customStatement(
        """
        INSERT INTO local_sales (local_id, stock_location_id, business_date, total, status, created_at, updated_at)
        VALUES (?, 'main', ?, ?, ?, ?, ?)
        """,
        [sale.$1, sale.$2, sale.$3, sale.$4, 1, 1],
      );
    }
  });
  tearDown(() async => db.close());

  test(
    'real sales amount, Saturday week, threshold, expiry and comparison',
    () async {
      final snapshot = await DashboardRepository(db)
          .load(user(['pos.sell']), now);
      expect(dashboardDate(dashboardWeekStart(now)), '2026-11-28');
      expect(snapshot.today!.salesCount, 1);
      expect(snapshot.today!.total.compact, '150');
      expect(snapshot.weeklyTotal.compact, '162.5');
      expect(snapshot.week.length, 7);
      expect(snapshot.comparisonPercent, closeTo(50, 0.001));
      expect(snapshot.alerts!.lowStockCount, 1);
      expect(snapshot.alerts!.nearExpiryCount, 1);
      expect(snapshot.sync.lastSyncedAt, isNull);
    },
  );

  test(
    'does not expose sales or inventory metrics without permissions',
    () async {
      final snapshot = await DashboardRepository(db).load(user([]), now);
      expect(snapshot.today, isNull);
      expect(snapshot.week, isEmpty);
      expect(snapshot.alerts, isNull);
      expect(snapshot.comparisonPercent, isNull);
    },
  );

  test('does not invent a percentage when last week has no sales', () async {
    final snapshot = await DashboardRepository(db)
        .load(user(['reports.view']), DateTime(2026, 12, 3));
    expect(snapshot.comparisonPercent, isNull);
    expect(snapshot.alerts, isNull);
  });
  test('authorized dashboard uses synced sales and AFN debt without mixing currencies', () async {
    await db.customStatement("""
      INSERT INTO local_finance_sales (id,customer_id,number,business_date,status,currency,total,paid,due,line_count,payments_json,is_deleted,server_updated_at)
      VALUES ('s','c','S','2026-12-04','completed','AFN','200','100','100',1,'[]',0,1),
      ('usd','c','U','2026-12-04','completed','USD','20','0','20',1,'[]',0,1)
      """);
    await db.customStatement(
      "UPDATE local_sales SET server_id='s',sync_state='synced' WHERE local_id='c'",
    );
    await db.customStatement(
      "INSERT INTO app_metadata(key,value,updated_at) VALUES ('finance.complete.v1:sales','1',1)",
    );
    final snapshot = await DashboardRepository(db)
        .load(user(['reports.view']), now);
    expect(snapshot.serverSales, isTrue);
    expect(snapshot.today!.total.compact, '200');
    expect(snapshot.owed!.compact, '100');
    final restricted = await DashboardRepository(db)
        .load(user(['pos.sell']), now);
    expect(restricted.serverSales, isFalse);
    expect(restricted.owed, isNull);
  });
}
