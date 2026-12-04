import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/finance/data/finance_repository.dart';
import 'package:businessos_pharmacy/features/finance/data/mobile_payment_queue.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  late PharmacyDatabase db;
  late MobilePaymentQueue queue;
  late MobileSyncRepository sync;
  final user = MobileRegistration(
    tenantId: 'tenant',
    tenantName: 'Pharmacy',
    activationId: 'a',
    accessToken: 'token',
    accessExpiresAt: DateTime(2030),
    leaseToken: 'lease',
    leaseExpiresAt: DateTime(2030),
    userId: '1',
    userName: 'Test',
    userEmail: 'test@example.invalid',
    permissions: [
      'customers.manage',
      'pos.sell',
      'purchases.manage',
      'purchases.pay',
    ],
    supportsInvoicePayments: true,
    serverBusinessDate: '2026-12-04',
  );
  Map<String, dynamic> sale(String due) => {
    'id': 'invoice',
    'customer_id': 'customer',
    'sale_number': 'S1',
    'business_date': '2026-12-04',
    'status': 'completed',
    'currency': 'AFN',
    'grand_total': '100',
    'paid_total': (FixedDecimal.parse('100') - FixedDecimal.parse(due))
        .toString(),
    'due_total': due,
    'lines': <Map<String, dynamic>>[],
    'payments': <Map<String, dynamic>>[],
    'is_deleted': false,
    'server_updated_at': '2026-12-04T00:00:00Z',
  };
  Future<void> pull(
    String stream,
    List<Map<String, dynamic>> data, {
    bool more = false,
    String cursor = 'a',
  }) => sync.applyPullPage(
    SyncPullPage(stream: stream, data: data, nextCursor: cursor, hasMore: more),
  );
  Future<String> enqueue({
    String amount = '30',
    String balance = '100',
    Future<void> Function()? authorize,
  }) => queue.enqueue(
    user: user,
    supplier: false,
    partyId: 'customer',
    invoiceId: 'invoice',
    expectedBalance: FixedDecimal.parse(balance),
    currency: 'AFN',
    amount: amount,
    method: 'cash',
    authorize: authorize ?? () async {},
  );
  setUp(() async {
    db = PharmacyDatabase(NativeDatabase.memory());
    queue = MobilePaymentQueue(db);
    sync = MobileSyncRepository(db);
    await pull('sales', [sale('100')]);
  });
  tearDown(() async => db.close());

  test('durable payment intent cannot double-submit or alter server balance before pull', () async {
    final key = await enqueue();
    final request = (await queue.requests(
      supplier: false,
      partyId: 'customer',
    )).single;
    expect(request.state, 'pending');
    expect(request.amount, '30.0000');
    expect(await sync.pendingOutbox(allowMobilePayments: false), isEmpty);
    expect((await sync.pendingOutbox()).single.payload['actor_id'], '1');
    expect(
      (await FinanceRepository(db).detail(
        supplier: false,
        partyId: 'customer',
      )).totals['AFN']!.due.compact,
      '100',
    );
    await expectLater(enqueue(), throwsStateError);
    final events = await sync.pendingOutbox();
    await sync.markSending(events);
    await sync.acknowledge(
      events.single,
      SyncPushResult(
        idempotencyKey: key,
        status: 'accepted',
        serverId: 'payment',
      ),
    );
    expect(
      (await queue.requests(supplier: false, partyId: 'customer')).single.state,
      'accepted',
    );
    await pull('customer_settlements', [
      {
        'id': 'payment',
        'customer_id': 'customer',
        'sale_id': 'invoice',
        'amount': '30',
        'currency': 'AFN',
        'method': 'cash',
        'paid_at': '2026-12-04T00:00:00Z',
        'is_deleted': false,
        'server_updated_at': '2026-12-04T00:00:00Z',
      },
    ]);
    expect(
      (await queue.requests(supplier: false, partyId: 'customer')).single.state,
      'accepted',
    );
    await pull('sales', [sale('70')]);
    expect(await queue.requests(supplier: false, partyId: 'customer'), isEmpty);
    expect(
      (await FinanceRepository(db).detail(
        supplier: false,
        partyId: 'customer',
      )).entries.where((e) => e.kind == 'payment'),
      hasLength(1),
    );
    await expectLater(enqueue(), throwsStateError);
    await enqueue(balance: '70');
  });

  test('invalid or unauthorized payment creates no outbox', () async {
    await expectLater(enqueue(amount: '101'), throwsFormatException);
    await expectLater(enqueue(amount: '0'), throwsFormatException);
    await expectLater(
      enqueue(authorize: () async => throw StateError('lease expired')),
      throwsStateError,
    );
    expect(await sync.pendingOutbox(), isEmpty);
  });

  test('rejected payment remains visible and blocks duplicate', () async {
    final key = await enqueue();
    final events = await sync.pendingOutbox();
    await sync.markSending(events);
    await sync.reject(
      events.single,
      SyncPushResult(
        idempotencyKey: key,
        status: 'rejected',
        message: 'Closed day',
        retryable: false,
      ),
    );
    final request = (await queue.requests(
      supplier: false,
      partyId: 'customer',
    )).single;
    expect(request.state, 'rejected');
    expect(request.error, 'Closed day');
    await expectLater(enqueue(), throwsStateError);
  });

  test('metadata replay preserves rows and unrelated checkpoints, resumes instead of restarting', () async {
    await pull('inventory', [], cursor: 'stock');
    await sync.prepareMetadataBackfill('sales');
    expect(await sync.checkpoint('sales'), isNull);
    expect(await sync.checkpoint('inventory'), 'stock');
    expect(
      (await FinanceRepository(
        db,
      ).detail(supplier: false, partyId: 'customer')).complete,
      isFalse,
    );
    await pull('sales', [sale('100')], more: true, cursor: 'page-one');
    await sync.prepareMetadataBackfill('sales');
    expect(await sync.checkpoint('sales'), 'page-one');
    await pull('sales', [], cursor: 'done');
    await sync.prepareMetadataBackfill('sales');
    expect(await sync.checkpoint('sales'), 'done');
    expect(
      (await FinanceRepository(
        db,
      ).detail(supplier: false, partyId: 'customer')).complete,
      isTrue,
    );
  });
  test('rejected requests can be archived by owner without deleting audit history', () async {
    final key = await enqueue();
    final events = await sync.pendingOutbox();
    expect(events.single.payload['expected_balance'], '100.0000');
    await sync.markSending(events);
    await sync.reject(
      events.single,
      SyncPushResult(
        idempotencyKey: key,
        status: 'rejected',
        message: 'Changed balance',
      ),
    );
    expect(await sync.rejectedRequests('other'), isEmpty);
    await expectLater(
      sync.archiveRejectedRequest(key, 'other'),
      throwsStateError,
    );
    expect((await sync.rejectedRequests('1')).single.key, key);
    await sync.archiveRejectedRequest(key, '1');
    expect(await queue.requests(supplier: false, partyId: 'customer'), isEmpty);
    expect((await sync.status()).rejected, 0);
    expect(
      (await db
              .customSelect(
                "SELECT status FROM sync_outbox_entries WHERE idempotency_key='$key'",
              )
              .getSingle())
          .read<String>('status'),
      'archived',
    );
    await enqueue();
    expect(await sync.pendingOutbox(), hasLength(1));
  });

  test(
    'legacy pending payment reconstructs the reviewed balance without rekeying',
    () async {
      final key = await enqueue();
      await db.customStatement(
        r"UPDATE sync_outbox_entries SET payload_json=json_remove(payload_json,'$.expected_balance') WHERE idempotency_key=?",
        [key],
      );
      await sync.upgradeLegacyPaymentRequests();
      final event = (await sync.pendingOutbox()).single;
      expect(event.idempotencyKey, key);
      expect(event.payload['expected_balance'], '100.0000');
    },
  );
}
