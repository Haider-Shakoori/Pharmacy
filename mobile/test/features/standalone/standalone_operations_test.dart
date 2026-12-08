import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_checkout_service.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:businessos_pharmacy/features/reports/data/offline_sales_summary.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_ledger.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_operations.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test(
    'group correction rolls back all lines and links one replacement',
    () async {
      final db = PharmacyDatabase(NativeDatabase.memory());
      addTearDown(db.close);
      final now = DateTime(2026, 12, 4, 10);
      final user = MobileRegistration(
        tenantId: 'tenant',
        tenantName: 'Pharmacy',
        activationId: 'activation',
        accessToken: '',
        accessExpiresAt: now.add(const Duration(days: 7)),
        leaseToken: 'test-only',
        leaseExpiresAt: now.add(const Duration(days: 7)),
        userId: '1',
        userName: 'Owner',
        userEmail: 'owner@example.test',
        deviceId: 'device',
        standalone: true,
        permissions: [
          'inventory.manage',
          'inventory.adjust',
          'purchases.manage',
          'purchases.pay',
          'accounting.manage',
        ],
      );
      final ops = StandaloneOperations(
        db,
        user,
        authorize: () async {},
        clock: () => now,
      );
      await ops.initialize();
      final location =
          (await db
                  .customSelect('SELECT id FROM local_stock_locations')
                  .getSingle())
              .read<String>('id');
      final supplier = await ops.addSupplier('GRP', 'Supplier', '');
      final m1 = await ops.addMedicine(
        code: 'G1',
        brand: 'Medicine 1',
        unit: 'tablet',
      );
      final m2 = await ops.addMedicine(
        code: 'G2',
        brand: 'Medicine 2',
        unit: 'tablet',
      );
      await ops.receiveLines(
        supplier: supplier,
        location: location,
        number: 'GROUP-OLD',
        lines: [
          StandalonePurchaseLine(
            medicine: m1,
            lot: '',
            quantity: '10',
            cost: '4',
            price: '8',
            expiry: '2027-12-04',
          ),
          StandalonePurchaseLine(
            medicine: m2,
            lot: '',
            quantity: '5',
            cost: '6',
            price: '10',
            expiry: '2027-12-04',
          ),
        ],
      );
      final group =
          (await db
                  .customSelect(
                    'SELECT id FROM local_standalone_purchase_groups',
                  )
                  .getSingle())
              .read<String>('id');
      final csv = await ops.groupedCorrectionTemplate(group);
      Future<String> correct(String input) => ops.correctPurchaseGroup(
        group: group,
        replacementNumber: 'GROUP-NEW',
        csv: input,
        reason: 'Incorrect receipt',
      );
      await expectLater(
        correct(csv.replaceFirst('"2027-12-04"', '"invalid"')),
        throwsA(anything),
      );
      expect(
        await db
            .customSelect(
              "SELECT id FROM local_finance_invoices WHERE status='cancelled'",
            )
            .get(),
        isEmpty,
      );
      expect(
        await db
            .customSelect('SELECT id FROM local_standalone_purchase_groups')
            .get(),
        hasLength(1),
      );
      final replacement = await correct(csv);
      expect(await correct(csv), replacement);
      final groups = await db
          .customSelect(
            'SELECT id,total,line_count FROM local_standalone_purchase_groups',
          )
          .get();
      expect(groups, hasLength(2));
      expect(
        groups.every(
          (g) =>
              g.read<String>('total') == '70.0000' &&
              g.read<int>('line_count') == 2,
        ),
        isTrue,
      );
      expect(
        await db
            .customSelect(
              "SELECT id FROM local_finance_invoices WHERE status='cancelled'",
            )
            .get(),
        hasLength(2),
      );
      expect(
        await db
            .customSelect(
              "SELECT id FROM local_finance_invoices WHERE status='open'",
            )
            .get(),
        hasLength(2),
      );
      expect(
        await db
            .customSelect(
              "SELECT id FROM local_stock_movement_history WHERE type='purchase_correction'",
            )
            .get(),
        hasLength(2),
      );
      expect(
        await db
            .customSelect(
              "SELECT entry_id FROM local_standalone_journal WHERE source_type='purchase_correction'",
            )
            .get(),
        hasLength(4),
      );
      expect(
        await db
            .customSelect('SELECT idempotency_key FROM sync_outbox_entries')
            .get(),
        isEmpty,
      );
    },
  );

  test('unpaid receipt correction is atomic and replay safe', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final now = DateTime(2026, 12, 4, 10);
    final user = MobileRegistration(
      tenantId: 'tenant',
      tenantName: 'Pharmacy',
      activationId: 'activation',
      accessToken: '',
      accessExpiresAt: now.add(const Duration(days: 7)),
      leaseToken: 'test-only',
      leaseExpiresAt: now.add(const Duration(days: 7)),
      userId: '1',
      userName: 'Owner',
      userEmail: 'owner@example.test',
      deviceId: 'device',
      standalone: true,
      permissions: [
        'inventory.manage',
        'inventory.adjust',
        'purchases.manage',
        'purchases.pay',
        'accounting.manage',
      ],
    );
    final ops = StandaloneOperations(
      db,
      user,
      authorize: () async {},
      clock: () => now,
    );
    await ops.initialize();
    final location =
        (await db
                .customSelect('SELECT id FROM local_stock_locations')
                .getSingle())
            .read<String>('id');
    final supplier = await ops.addSupplier('COR', 'Supplier', '');
    final medicine = await ops.addMedicine(
      code: 'COR-M',
      brand: 'Medicine',
      unit: 'tablet',
    );
    final invoice = await ops.receive(
      medicine: medicine,
      supplier: supplier,
      location: location,
      number: 'OLD',
      lot: '',
      quantity: '10',
      cost: '4',
      price: '10',
      expiry: '2027-12-04',
    );
    Future<String> correct(String number, String quantity) =>
        ops.correctReceipt(
          invoice: invoice,
          replacementNumber: number,
          lot: '',
          quantity: quantity,
          cost: '5',
          price: '10',
          expiry: '2027-12-04',
          reason: 'Incorrect quantity',
        );
    await expectLater(correct('OLD', '8'), throwsStateError);
    expect(
      (await db
              .customSelect(
                "SELECT status FROM local_finance_invoices WHERE number='OLD'",
              )
              .getSingle())
          .read<String>('status'),
      'open',
    );
    expect(
      (await db
              .customSelect(
                'SELECT available_quantity FROM local_inventory_batches',
              )
              .getSingle())
          .read<String>('available_quantity'),
      '10.0000',
    );
    final replacement = await correct('NEW', '8');
    expect(await correct('NEW', '8'), replacement);
    await expectLater(correct('NEW', '7'), throwsStateError);
    final old = await db
        .customSelect(
          "SELECT status,total,due FROM local_finance_invoices WHERE number='OLD'",
        )
        .getSingle();
    expect(old.read<String>('status'), 'cancelled');
    expect(old.read<String>('total'), '40.0000');
    expect(old.read<String>('due'), '0.0000');
    final revised = await db
        .customSelect(
          "SELECT id,total,due FROM local_finance_invoices WHERE number='NEW'",
        )
        .getSingle();
    expect(revised.read<String>('id'), replacement);
    expect(revised.read<String>('total'), '40.0000');
    expect(revised.read<String>('due'), '40.0000');
    final stocks = await db
        .customSelect('SELECT available_quantity FROM local_inventory_batches')
        .get();
    expect(
      stocks.map((x) => x.read<String>('available_quantity')),
      unorderedEquals(['0.0000', '8.0000']),
    );
    expect(
      await db
          .customSelect(
            "SELECT id FROM local_stock_movement_history WHERE type='purchase_correction'",
          )
          .get(),
      hasLength(1),
    );
    expect(
      await db
          .customSelect(
            "SELECT entry_id FROM local_standalone_journal WHERE source_type='purchase_correction'",
          )
          .get(),
      hasLength(2),
    );
    expect(
      await db
          .customSelect('SELECT idempotency_key FROM sync_outbox_entries')
          .get(),
      isEmpty,
    );
  });

  test(
    'supplier refund settles debt first and requires confirmed money',
    () async {
      final db = PharmacyDatabase(NativeDatabase.memory());
      addTearDown(db.close);
      final now = DateTime(2026, 12, 4, 10);
      final user = MobileRegistration(
        tenantId: 'tenant',
        tenantName: 'Pharmacy',
        activationId: 'activation',
        accessToken: '',
        accessExpiresAt: now.add(const Duration(days: 7)),
        leaseToken: 'test-only',
        leaseExpiresAt: now.add(const Duration(days: 7)),
        userId: '1',
        userName: 'Owner',
        userEmail: 'owner@example.test',
        deviceId: 'device',
        standalone: true,
        permissions: [
          'inventory.manage',
          'inventory.adjust',
          'purchases.manage',
          'purchases.pay',
          'accounting.manage',
        ],
      );
      final ops = StandaloneOperations(
        db,
        user,
        authorize: () async {},
        clock: () => now,
      );
      await ops.initialize();
      final location =
          (await db
                  .customSelect('SELECT id FROM local_stock_locations')
                  .getSingle())
              .read<String>('id');
      final supplier = await ops.addSupplier('S1', 'Supplier', '');
      final medicine = await ops.addMedicine(
        code: 'M1',
        brand: 'Medicine',
        unit: 'tablet',
      );
      final invoice = await ops.receive(
        medicine: medicine,
        supplier: supplier,
        location: location,
        number: 'INV1',
        lot: '',
        quantity: '10',
        cost: '4',
        price: '10',
        expiry: '2027-12-04',
      );
      final batch =
          (await db
                  .customSelect('SELECT id FROM local_inventory_batches')
                  .getSingle())
              .read<String>('id');
      await ops.pay(
        supplier: true,
        invoice: invoice,
        location: location,
        method: 'bank',
        value: '32',
      );
      await expectLater(
        ops.supplierReturn(batch, invoice, '3', 'Return'),
        throwsStateError,
      );
      expect(
        (await db
                .customSelect(
                  'SELECT available_quantity FROM local_inventory_batches',
                )
                .getSingle())
            .read<String>('available_quantity'),
        '10.0000',
      );
      await ops.supplierReturn(
        batch,
        invoice,
        '3',
        'Return',
        refundMethod: 'bank',
        confirmedRefund: '4',
      );
      final first = await db
          .customSelect(
            'SELECT total,paid,due,status FROM local_finance_invoices',
          )
          .getSingle();
      expect(first.read<String>('total'), '28.0000');
      expect(first.read<String>('paid'), '28.0000');
      expect(first.read<String>('due'), '0.0000');
      expect(first.read<String>('status'), 'paid');
      await ops.supplierReturn(
        batch,
        invoice,
        '1',
        'Return paid stock',
        refundMethod: 'bank',
        confirmedRefund: '4',
      );
      final second = await db
          .customSelect('SELECT total,paid,due FROM local_finance_invoices')
          .getSingle();
      expect(second.read<String>('total'), '24.0000');
      expect(second.read<String>('paid'), '24.0000');
      expect(second.read<String>('due'), '0.0000');
      final journal = await db
          .customSelect(
            "SELECT account,debit,credit FROM local_standalone_journal WHERE source_type='supplier_credit_note'",
          )
          .get();
      FixedDecimal sum(String account, String side) => journal
          .where((r) => r.read<String>('account') == account)
          .fold(
            FixedDecimal.zero,
            (total, r) => total + FixedDecimal.parse(r.read<String>(side)),
          );
      expect(sum('accounts_payable', 'debit').toString(), '8.0000');
      expect(sum('bank', 'debit').toString(), '8.0000');
      expect(sum('inventory', 'credit').toString(), '16.0000');
      expect(
        await db
            .customSelect('SELECT idempotency_key FROM sync_outbox_entries')
            .get(),
        isEmpty,
      );
    },
  );

  test('standalone walk-in adjustment is audited and never queued', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final now = DateTime(2026, 12, 4, 10);
    final user = MobileRegistration(
      tenantId: 'tenant',
      tenantName: 'Pharmacy',
      activationId: 'activation',
      accessToken: '',
      accessExpiresAt: now.add(const Duration(days: 7)),
      leaseToken: 'test-only',
      leaseExpiresAt: now.add(const Duration(days: 7)),
      userId: '1',
      userName: 'Owner',
      userEmail: 'owner@example.test',
      deviceId: 'device',
      standalone: true,
      permissions: [
        'pos.sell',
        'pos.price_override',
        'inventory.manage',
        'purchases.manage',
        'accounting.manage',
        'daily_closing.perform',
        'settings.manage',
      ],
    );
    final ops = StandaloneOperations(
      db,
      user,
      authorize: () async {},
      clock: () => now,
    );
    await ops.initialize();
    final location =
        (await db
                .customSelect('SELECT id FROM local_stock_locations')
                .getSingle())
            .read<String>('id');
    final supplier = await ops.addSupplier('S1', 'Supplier', '');
    final a = await ops.addMedicine(code: 'A', brand: 'A', unit: 'tablet');
    final b = await ops.addMedicine(code: 'B', brand: 'B', unit: 'tablet');
    for (final (medicine, price) in [(a, '200'), (b, '280')]) {
      await ops.receive(
        medicine: medicine,
        supplier: supplier,
        location: location,
        number: medicine,
        lot: '',
        quantity: '10',
        cost: '20',
        price: price,
        expiry: '2027-12-04',
      );
    }
    await ops.openShift(location, '100');
    final pos = OfflinePosCheckoutService(
      db,
      authorizeTransaction: () async {},
      standaloneAuthority: StandaloneLedger.identity(user),
      clock: () => now,
    );
    OfflinePosCheckoutRequest request({
      String target = '500',
      String method = 'cash',
      bool allowed = true,
    }) => OfflinePosCheckoutRequest(
      stockLocationId: location,
      cashierUserId: user.userId,
      permissions: allowed ? user.permissions.toSet() : {'pos.sell'},
      walkInTotal: target,
      lines: [
        OfflinePosLineInput(medicineId: a, quantity: '1', unitPrice: '200'),
        OfflinePosLineInput(medicineId: b, quantity: '1', unitPrice: '280'),
      ],
      payments: [OfflinePosPaymentInput(method: method, amount: '500')],
    );

    await expectLater(
      pos.checkout(request()),
      throwsA(isA<OfflinePosException>()),
    );
    await ops.setWalkInAdjustmentEnabled(true);
    await expectLater(
      pos.checkout(request(target: '479')),
      throwsA(isA<OfflinePosException>()),
    );
    await expectLater(
      pos.checkout(request(method: 'bank')),
      throwsA(isA<OfflinePosException>()),
    );
    await expectLater(
      pos.checkout(request(allowed: false)),
      throwsA(isA<OfflinePosException>()),
    );
    final result = await pos.checkout(request());
    expect(result.total.toString(), '500.0000');
    expect(result.changeAmount.isZero, isTrue);
    final lines = await db
        .customSelect('SELECT medicine_id,line_total FROM local_sale_lines')
        .get();
    expect(
      {
        for (final row in lines)
          row.read<String>('medicine_id'): row.read<String>('line_total'),
      },
      {a: '208.3333', b: '291.6667'},
    );
    final audit = await db
        .customSelect(
          "SELECT value FROM app_metadata WHERE key LIKE 'sale.walk_in_adjustment.v1:%'",
        )
        .getSingle();
    expect(audit.read<String>('value'), contains('"original":"480.0000"'));
    expect(audit.read<String>('value'), contains('"adjusted":"500.0000"'));
    expect(
      await db
          .customSelect('SELECT idempotency_key FROM sync_outbox_entries')
          .get(),
      isEmpty,
    );
    final stock = await db
        .customSelect(
          'SELECT sale_price,available_quantity FROM local_inventory_batches',
        )
        .get();
    expect(stock.map((row) => row.read<String>('sale_price')).toSet(), {
      '200.0000',
      '280.0000',
    });
    expect(
      stock.every((row) => row.read<String>('available_quantity') == '9.0000'),
      isTrue,
    );
  });

  test('optional printed lots retain distinct receipt identities', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final now = DateTime(2026, 12, 4, 10);
    final user = MobileRegistration(
      tenantId: 'tenant',
      tenantName: 'Pharmacy',
      activationId: 'activation',
      accessToken: '',
      accessExpiresAt: now.add(const Duration(days: 7)),
      leaseToken: 'test-only',
      leaseExpiresAt: now.add(const Duration(days: 7)),
      userId: '1',
      userName: 'Owner',
      userEmail: 'owner@example.test',
      deviceId: 'device',
      standalone: true,
      permissions: [
        'inventory.manage',
        'purchases.manage',
        'accounting.manage',
      ],
    );
    final ops = StandaloneOperations(
      db,
      user,
      authorize: () async {},
      clock: () => now,
    );
    await ops.initialize();
    final location =
        (await db
                .customSelect('SELECT id FROM local_stock_locations')
                .getSingle())
            .read<String>('id');
    final medicine = await ops.addMedicine(
      code: 'M1',
      brand: 'Test medicine',
      unit: 'tablet',
    );
    final supplier = await ops.addSupplier('S1', 'Supplier', '');

    Future<String> receive(String number, String lot) => ops.receive(
      medicine: medicine,
      supplier: supplier,
      location: location,
      number: number,
      lot: lot,
      quantity: '5',
      cost: '4',
      price: '10',
      expiry: '2027-12-04',
    );

    final first = await receive('INV1', '');
    final second = await receive('INV2', '   ');
    expect(first, isNot(second));
    final batches = await db
        .customSelect('SELECT id, batch_number FROM local_inventory_batches')
        .get();
    expect(batches, hasLength(2));
    expect(batches.map((row) => row.read<String>('id')).toSet(), hasLength(2));
    expect(
      batches.every((row) => row.read<String>('batch_number').isEmpty),
      isTrue,
    );
    final provenance = await db
        .customSelect(
          "SELECT receipt_id FROM local_return_provenance WHERE kind='batch'",
        )
        .get();
    expect(
      provenance.map((row) => row.read<String>('receipt_id')).toSet(),
      hasLength(2),
    );
    await expectLater(
      receive('INV3', List.filled(121, 'X').join()),
      throwsFormatException,
    );
    expect(
      await db.customSelect('SELECT id FROM local_inventory_batches').get(),
      hasLength(2),
    );
  });

  test('standalone owner posts an entire pharmacy day without sync', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final now = DateTime(2026, 12, 4, 10);
    final user = MobileRegistration(
      tenantId: 'tenant',
      tenantName: 'Pharmacy',
      activationId: 'activation',
      accessToken: '',
      accessExpiresAt: now.add(const Duration(days: 7)),
      leaseToken: 'test-only',
      leaseExpiresAt: now.add(const Duration(days: 7)),
      userId: '1',
      userName: 'Owner',
      userEmail: 'owner@example.test',
      deviceId: 'device',
      standalone: true,
      permissions: [
        'pos.sell',
        'inventory.manage',
        'inventory.adjust',
        'purchases.manage',
        'purchases.pay',
        'accounting.manage',
        'customers.manage',
        'daily_closing.perform',
      ],
    );
    final ops = StandaloneOperations(
      db,
      user,
      authorize: () async {},
      clock: () => now,
    );
    await ops.initialize();
    await ops.initialize();
    final location =
        (await db
                .customSelect('SELECT id FROM local_stock_locations')
                .getSingle())
            .read<String>('id');
    final medicine = await ops.addMedicine(
      code: 'M1',
      brand: 'Test medicine',
      unit: 'tablet',
    );
    final supplier = await ops.addSupplier('S1', 'Supplier', '');
    final customer = await ops.addCustomer('Customer', '', '20');
    final shift = await ops.openShift(location, '100');
    final invoice = await ops.receive(
      medicine: medicine,
      supplier: supplier,
      location: location,
      number: 'INV1',
      lot: 'LOT1',
      quantity: '20',
      cost: '4',
      price: '10',
      expiry: '2027-12-04',
    );
    final batch =
        (await db
                .customSelect('SELECT id FROM local_inventory_batches')
                .getSingle())
            .read<String>('id');
    final pos = OfflinePosCheckoutService(
      db,
      authorizeTransaction: () async {},
      standaloneAuthority: StandaloneLedger.identity(user),
      clock: () => now,
    );
    OfflinePosCheckoutRequest sale(String qty, String method, String payment) =>
        OfflinePosCheckoutRequest(
          stockLocationId: location,
          cashierUserId: user.userId,
          permissions: user.permissions.toSet(),
          customerId: customer,
          allowCredit: true,
          lines: [
            OfflinePosLineInput(
              medicineId: medicine,
              quantity: qty,
              unitPrice: '10',
            ),
          ],
          payments: [OfflinePosPaymentInput(method: method, amount: payment)],
        );
    await pos.checkout(sale('2', 'cash', '25'));
    await pos.checkout(sale('1', 'credit', '10'));
    final creditSale =
        (await db
                .customSelect(
                  "SELECT id FROM local_finance_sales WHERE due='10.0000'",
                )
                .getSingle())
            .read<String>('id');
    final payment = await ops.pay(
      supplier: false,
      invoice: creditSale,
      location: location,
      method: 'cash',
      value: '5',
    );
    await ops.reverse(payment, 'Correction');
    await expectLater(ops.reverse(payment, 'Duplicate'), throwsStateError);
    await ops.supplierReturn(batch, invoice, '2', 'Supplier accepted');
    final paid = await ops.pay(
      supplier: true,
      invoice: invoice,
      location: location,
      method: 'bank',
      value: '10',
    );
    expect(
      (await db
              .customSelect('SELECT due FROM local_finance_invoices')
              .getSingle())
          .read<String>('due'),
      '62.0000',
    );
    await ops.reverse(paid, 'Correction');
    expect(
      (await db
              .customSelect('SELECT due FROM local_finance_invoices')
              .getSingle())
          .read<String>('due'),
      '72.0000',
    );
    final other = await ops.addLocation('OTHER', 'Other');
    await ops.transfer(batch, other, '3', 'Restock');
    final rows = await db
        .customSelect('SELECT available_quantity FROM local_inventory_batches')
        .get();
    expect(
      rows
          .fold(
            FixedDecimal.zero,
            (total, row) =>
                total +
                FixedDecimal.parse(row.read<String>('available_quantity')),
          )
          .compact,
      '15',
    );
    expect((await ops.closeShift(shift, '120', '')).isZero, isTrue);
    expect(
      (await ops.finalizeDay(location, '2026-12-04', '120', '')).isZero,
      isTrue,
    );
    await expectLater(pos.checkout(sale('1', 'cash', '10')), throwsStateError);
    final summary = await OfflineSalesSummaryRepository(
      db,
      includeServer: true,
    ).forBusinessDate('2026-12-04');
    expect(summary.salesCount, 2);
    expect(summary.total.compact, '30');
    expect(summary.pendingSync, 0);
    expect(
      (await db
              .customSelect('SELECT COUNT(*) AS n FROM sync_outbox_entries')
              .getSingle())
          .read<int>('n'),
      0,
    );
    final entries = await db
        .customSelect(
          'SELECT entry_id,debit,credit FROM local_standalone_journal',
        )
        .get();
    final sums = <String, FixedDecimal>{};
    for (final row in entries) {
      final key = row.read<String>('entry_id');
      sums[key] =
          (sums[key] ?? FixedDecimal.zero) +
          FixedDecimal.parse(row.read<String>('debit')) -
          FixedDecimal.parse(row.read<String>('credit'));
    }
    expect(sums.length, greaterThan(5));
    expect(sums.values.every((amount) => amount.isZero), isTrue);
  });
}
