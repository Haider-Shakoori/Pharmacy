import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/reports/data/offline_sales_summary.dart';
import 'package:businessos_pharmacy/features/reports/data/report_analytics_repository.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  late PharmacyDatabase db;
  late MobileSyncRepository sync;
  late ReportAnalyticsRepository repo;
  final today = DateTime(2026, 12, 4);
  final period = ReportPeriod(DateTime(2026, 12, 1), today);
  setUp(() {
    db = PharmacyDatabase(NativeDatabase.memory());
    sync = MobileSyncRepository(db);
    repo = ReportAnalyticsRepository(db);
  });
  tearDown(() async => db.close());
  Future<void> pull(
    String stream,
    List<Map<String, dynamic>> rows, {
    bool more = false,
    String cursor = 'a',
  }) => sync.applyPullPage(
    SyncPullPage(stream: stream, data: rows, nextCursor: cursor, hasMore: more),
  );
  Map<String, dynamic> sale(
    String id, {
    String currency = 'AFN',
    String date = '2026-12-04',
    String status = 'completed',
    String? cost = '40',
    String due = '20',
    String? key,
  }) => {
    'id': id,
    'customer_id': 'c',
    'sale_number': 'S-$id',
    'business_date': date,
    'status': status,
    'currency': currency,
    'grand_total': '100',
    'paid_total': '80',
    'due_total': due,
    'tax_total': '5',
    'change_total': '20',
    'created_by': 'cashier',
    'idempotency_key': key,
    'lines': [
      {'id': 'line', 'medicine_id': 'm', 'quantity': '2', 'cost_total': cost},
    ],
    'payments': [
      {'method': 'cash', 'amount': '100'},
    ],
    'is_deleted': false,
    'server_updated_at': '2026-12-04T00:00:00Z',
  };
  Future<void> local(
    String id, {
    String? serverId,
    String state = 'pending',
  }) async {
    await db.customStatement(
      """
      INSERT INTO local_sales(local_id,server_id,stock_location_id,business_date,status,sync_state,total,change_amount,created_at,updated_at)
      VALUES (?,?,'main','2026-12-04','completed',?,'50','10',1,1)
    """,
      [id, serverId, state],
    );
    await db.customStatement(
      "INSERT INTO local_sale_lines(local_id,sale_local_id,medicine_id,quantity,unit_price,line_total) VALUES (?,?,'m','2','25','50')",
      ['line-$id', id],
    );
    await db.customStatement(
      "INSERT INTO local_sale_batch_allocations(local_id,sale_line_local_id,product_batch_id,quantity,unit_cost,created_at) VALUES (?,?,'batch','2','10',1)",
      ['alloc-$id', 'line-$id'],
    );
    await db.customStatement(
      "INSERT INTO local_sale_payments(local_id,sale_local_id,method,amount) VALUES (?,?,'cash','60')",
      ['pay-$id', id],
    );
  }

  test(
    'merges server and pending device sales, exact gross profit and net cash',
    () async {
      await pull('sales', [
        sale('server'),
        sale('held', status: 'held'),
        sale('usd', currency: 'USD'),
      ]);
      await local('already', serverId: 'server', state: 'synced');
      await local('pending');
      await local('rejected', state: 'rejected');
      final d = await repo.sales(period);
      expect(d.complete, isTrue);
      expect(d.currencies['AFN']!.total.compact, '150');
      expect(d.currencies['AFN']!.gross!.compact, '85');
      expect(d.currencies['AFN']!.margin, closeTo(85 / 145 * 100, 0.001));
      expect(d.currencies['USD']!.total.compact, '100');
      expect(d.byPayment['cash']!.compact, '130');
      expect(d.quantities['m']!.compact, '4');
      expect(d.localOnly, 1);
      expect(d.rejected, 1);
      expect(d.trend.last.salesCount, 2);
      expect(d.trend.first.total.compact, '0');
      final dashboard = await OfflineSalesSummaryRepository(
        db,
        includeServer: true,
      ).forBusinessDate('2026-12-04');
      expect(dashboard.total.compact, '150');
    },
  );
  test('idempotency match avoids double count if server sale exists before acknowledgement', () async {
    await local('pending');
    await db.customStatement("""
      INSERT INTO sync_outbox_entries(idempotency_key,aggregate_type,aggregate_id,event_type,payload_json,created_at,updated_at)
      VALUES ('key','sale','pending','sale.completed','{}',1,1)
    """);
    await pull('sales', [sale('server', key: 'key')]);
    expect((await repo.sales(period)).currencies['AFN']!.total.compact, '100');
    expect(
      (await OfflineSalesSummaryRepository(
        db,
        includeServer: true,
      ).forBusinessDate(period.to)).total.compact,
      '100',
    );
  });
  test('missing costs do not become zero cost or invented profit', () async {
    await pull('sales', [sale('missing', cost: null)], more: true);
    final d = await repo.sales(period);
    expect(d.complete, isFalse);
    expect(d.currencies['AFN']!.gross, isNull);
    expect(d.currencies['AFN']!.margin, isNull);
    await pull('sales', [], cursor: 'done');
    expect((await repo.sales(period)).complete, isTrue);
    expect((await repo.sales(period)).currencies['AFN']!.gross, isNull);
  });
  test('offline allocation gaps hide profit, complete local costs remain available', () async {
    await local('pending');
    expect((await repo.sales(period)).currencies['AFN']!.gross!.compact, '30');
    await db.customStatement("DELETE FROM local_sale_batch_allocations");
    expect((await repo.sales(period)).currencies['AFN']!.gross, isNull);
  });
  test('aging uses disjoint inclusive bands, different currencies, no held or future-date assumptions', () async {
    String days(int n) =>
        reportDate(DateTime(today.year, today.month, today.day - n));
    await pull('sales', [
      sale('a', date: days(30)),
      sale('b', date: days(31)),
      sale('c', date: days(60)),
      sale('d', date: days(61)),
      sale('e', date: days(90)),
      sale('f', date: days(91)),
      sale('g', date: days(-1)),
      sale('usd', currency: 'USD'),
      sale('held', status: 'held'),
    ]);
    final d = await repo.aging(today);
    expect(d.complete, isTrue);
    expect(d.amounts['AFN']!.map((n) => n.compact), [
      '20',
      '40',
      '40',
      '20',
      '20',
    ]);
    expect(d.amounts['USD']!.first.compact, '20');
  });
  test('stock excludes unsellable from sale valuation but includes physical expiry risk', () async {
    await db.customStatement(
      "INSERT INTO local_medicines(id,brand_name) VALUES ('m','Medicine')",
    );
    for (final (id, days, status, qty) in [
      ('a', 0, 'active', '2.5'),
      ('b', -1, 'active', '3'),
      ('c', 20, 'quarantined', '4'),
      ('d', 91, 'active', '1'),
    ]) {
      await db.customStatement(
        """
        INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,purchase_cost,sale_price,status,expires_at)
        VALUES (?,'m','main',?,?,'10','20',?,?)
      """,
        [
          id,
          id,
          qty,
          status,
          DateTime(
                today.year,
                today.month,
                today.day + days,
              ).millisecondsSinceEpoch ~/
              1000,
        ],
      );
    }
    final d = await repo.stock(today);
    expect(d.cost.compact, '35');
    expect(d.retail.compact, '70');
    expect(d.expired.compact, '30');
    expect(d.near30.compact, '65');
    expect(d.near90.compact, '65');
    expect(d.sellableBatches, 2);
  });
  test('daily closing preserves negative variance and older snapshots do not overwrite', () async {
    final item = {
      'id': 'close',
      'stock_location_id': 'main',
      'business_date': '2026-12-04',
      'status': 'finalized',
      'expected_cash': '100',
      'counted_cash': '90',
      'variance': '-10',
      'is_deleted': false,
      'server_updated_at': '2026-12-04T00:00:00Z',
    };
    await pull('daily_closings', [item]);
    await pull('daily_closings', [
      {...item, 'variance': '0', 'server_updated_at': '2026-12-03T00:00:00Z'},
    ]);
    final row = (await repo.closings(period)).single;
    expect(row.variance, '-10.0000');
    expect(row.counted, '90.0000');
    expect((await repo.coverage('daily_closings')).$1, isTrue);
  });
  test('previous period has equal duration and reversed or overly broad dates are rejected', () {
    expect(period.previous.from, '2026-11-27');
    expect(period.previous.to, '2026-11-30');
    expect(
      () => ReportPeriod(today, DateTime(2026, 12, 1)),
      throwsArgumentError,
    );
    expect(() => ReportPeriod(DateTime(2024), today), throwsArgumentError);
  });
  test(
    'legacy server sale with missing change does not fabricate cash collected',
    () async {
      final old = sale('legacy')..remove('change_total');
      await pull('sales', [old]);
      final report = await repo.sales(period);
      expect(report.currencies['AFN']!.total.compact, '100');
      expect(report.byPayment['cash'], isNull);
      expect(report.unknownCashChange, 1);
    },
  );
}
