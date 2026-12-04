import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/finance/data/finance_repository.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  late PharmacyDatabase db;
  late MobileSyncRepository sync;
  late FinanceRepository repo;
  setUp(() {
    db = PharmacyDatabase(NativeDatabase.memory());
    sync = MobileSyncRepository(db);
    repo = FinanceRepository(db);
  });
  tearDown(() async => db.close());

  Future<void> pull(
    String stream,
    List<Map<String, dynamic>> rows, {
    bool more = false,
    String cursor = 'one',
  }) => sync.applyPullPage(
    SyncPullPage(stream: stream, data: rows, nextCursor: cursor, hasMore: more),
  );

  Map<String, dynamic> sale(
    String id,
    String customer,
    String total,
    String paid,
    String due, {
    String currency = 'AFN',
    String status = 'completed',
    String date = '2026-11-01',
    String stamp = '2026-12-04T00:00:00Z',
  }) => {
    'id': id,
    'customer_id': customer,
    'sale_number': 'S-$id',
    'business_date': date,
    'status': status,
    'currency': currency,
    'grand_total': total,
    'paid_total': paid,
    'due_total': due,
    'lines': [
      {'id': 'line'},
    ],
    'payments': <Map<String, dynamic>>[],
    'is_deleted': false,
    'server_updated_at': stamp,
  };
  Map<String, dynamic> invoice(
    String id,
    String supplier,
    String due, {
    String status = 'partially_paid',
    String currency = 'AFN',
  }) => {
    'id': id,
    'supplier_id': supplier,
    'invoice_number': 'I-$id',
    'invoice_date': '2026-11-01',
    'due_date': '2026-12-01',
    'status': status,
    'currency': currency,
    'grand_total': '100',
    'paid_total': '20',
    'balance_due': due,
    'is_deleted': false,
    'server_updated_at': '2026-12-04T00:00:00Z',
  };

  test(
    'customer credit metadata preserved on legacy snapshot; literal search',
    () async {
      final item = {
        'id': 'c',
        'name': 'Test 5%',
        'phone': '0799123456',
        'credit_limit': '20000',
        'email': 'a@example.invalid',
        'is_deleted': false,
        'server_created_at': '2024-01-01T00:00:00Z',
        'server_updated_at': '2026-12-04T00:00:00Z',
      };
      await pull('customers', [item]);
      await pull('customers', [
        {
          'id': 'c',
          'name': 'Test 5%',
          'is_deleted': false,
          'server_updated_at': '2026-12-04T01:00:00Z',
        },
      ]);
      final party = (await repo.parties(
        supplier: false,
        search: '%',
      )).items.single;
      expect(party.creditLimit!.compact, '20000');
      expect(party.email, 'a@example.invalid');
      expect(party.createdAt, '2024-01-01T00:00:00Z');
    },
  );

  test('partial stream does not expose complete balance; currencies and parties remain separate', () async {
    expect(
      (await repo.detail(supplier: false, partyId: 'c')).complete,
      isFalse,
    );
    await pull('sales', [
      sale('a', 'c', '100.125', '25.125', '75'),
    ], more: true);
    expect(
      (await repo.detail(supplier: false, partyId: 'c')).complete,
      isFalse,
    );
    await pull('sales', [
      sale('b', 'c', '20', '0', '20', currency: 'USD'),
      sale('d', 'other', '1000', '0', '1000'),
      sale('e', 'c', '900', '0', '900', status: 'held'),
      sale('f', 'c', '40', '10', '30', date: '2025-12-01'),
    ], cursor: 'two');
    final detail = await repo.detail(
      supplier: false,
      partyId: 'c',
      now: DateTime(2026, 12, 4),
    );
    expect(detail.complete, isTrue);
    expect(detail.totals['AFN']!.due.compact, '105');
    expect(detail.totals['AFN']!.yearly.compact, '100.125');
    expect(detail.totals['AFN']!.oldest, '2025-12-01');
    expect(detail.totals['USD']!.due.compact, '20');
    expect(detail.entries, hasLength(3));
  });

  test(
    'server sale updates replace amounts and older versions cannot overwrite',
    () async {
      await pull('sales', [sale('a', 'c', '100', '20', '80')]);
      await pull('sales', [
        sale('a', 'c', '100', '90', '10', stamp: '2026-12-04T01:00:00Z'),
      ]);
      await pull('sales', [sale('a', 'c', '100', '20', '80')]);
      final detail = await repo.detail(supplier: false, partyId: 'c');
      expect(detail.totals['AFN']!.due.compact, '10');
      expect(detail.entries, hasLength(1));
      await expectLater(
        pull('sales', [sale('bad', 'c', '100', '0', '-1')], cursor: 'bad'),
        throwsFormatException,
      );
      expect(await sync.checkpoint('sales'), 'one');
    },
  );

  test(
    'local sales are not double counted once server record arrives',
    () async {
      await db.customStatement("""
      INSERT INTO local_sales(local_id,server_id,customer_id,stock_location_id,business_date,status,created_at,updated_at,total)
      VALUES ('local','server','c','main','2026-12-04','completed',1,1,'50')
    """);
      expect(
        (await repo.detail(supplier: false, partyId: 'c')).pendingLocal,
        1,
      );
      await pull('sales', [sale('server', 'c', '50', '50', '0')]);
      final detail = await repo.detail(supplier: false, partyId: 'c');
      expect(detail.pendingLocal, 0);
      expect(detail.totals['AFN']!.yearly.compact, '50');
    },
  );

  test(
    'supplier invoice balance is not reduced again by recorded payment history',
    () async {
      await pull('purchase_invoices', [
        invoice('a', 's', '80'),
        invoice('b', 's', '80', status: 'cancelled'),
        invoice('c', 'other', '80'),
      ]);
      await pull('supplier_payments', [
        {
          'id': 'p',
          'supplier_id': 's',
          'purchase_invoice_id': 'a',
          'payment_number': 'PAY1',
          'amount': '20',
          'currency': 'AFN',
          'method': 'cash',
          'paid_at': '2026-12-04T00:00:00Z',
          'is_deleted': false,
          'server_updated_at': '2026-12-04T00:00:00Z',
        },
      ]);
      final detail = await repo.detail(supplier: true, partyId: 's');
      expect(detail.complete, isTrue);
      expect(detail.paymentHistoryComplete, isTrue);
      expect(detail.totals['AFN']!.due.compact, '80');
      expect(detail.entries.first.kind, 'payment');
      expect(detail.entries, hasLength(2));
    },
  );

  test('finance links stay on registered tenant and payment paths match server forms', () {
    const base = 'https://pharmacy.platform.darmaltoon.com';
    expect(
      financeWebUrl(base, financePaymentPath(false, 'c')).toString(),
      '$base/customers/c',
    );
    expect(
      financeWebUrl(base, financePaymentPath(true, 's')).toString(),
      '$base/suppliers/s/edit',
    );
    expect(
      financeWebUrl('https://darmaltoon.com.evil.example', ['customers', 'c']),
      isNull,
    );
    expect(
      financeWebUrl('http://pharmacy.darmaltoon.com', ['accounting']),
      isNull,
    );
    expect(financeWebUrl(base, ['customers', '../other']), isNull);
    expect(reminderPhone('0799 123 456'), '93799123456');
    expect(reminderPhone('+93 799 123 456'), '93799123456');
    expect(reminderPhone('invalid'), isNull);
  });
}
