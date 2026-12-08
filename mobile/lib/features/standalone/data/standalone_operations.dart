import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_checkout_service.dart';
import 'package:businessos_pharmacy/features/purchasing/domain/purchase_return_calculator.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_csv.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_ledger.dart';
import 'package:drift/drift.dart';
import 'package:uuid/uuid.dart';

/// Single-device standalone authority. Every stock and money mutation is
/// atomic and permission checked; no operation creates an upload event.
class StandaloneOperations {
  StandaloneOperations(
    this.db,
    this.user, {
    required this.authorize,
    DateTime Function()? clock,
  }) : clock = clock ?? DateTime.now;
  final PharmacyDatabase db;
  final MobileRegistration user;
  final Future<void> Function() authorize;
  final DateTime Function() clock;
  StandaloneLedger get ledger => StandaloneLedger(db);
  String get actor => user.userId;
  String id() => const Uuid().v4();
  int stamp(DateTime now) => now.millisecondsSinceEpoch ~/ 1000;
  String requiredText(String value, {int max = 200}) {
    final s = value.trim();
    if (s.isEmpty || s.length > max) {
      throw const FormatException('Required text is missing or too long.');
    }
    return s;
  }

  /// Printed batch numbers are optional; the generated batch ID is the
  /// authoritative identity, including for otherwise identical receipts.
  String normalizeLot(String value) {
    final lot = value.trim();
    if (lot.length > 120) {
      throw const FormatException('Batch number is too long.');
    }
    return lot;
  }

  /// Records a multi-line supplier receipt as one atomic local submission.
  /// Each line receives a deterministic invoice suffix so legacy single-line
  /// storage remains compatible while the caller gets the complete group.
  Future<List<String>> receiveLines({
    required String supplier,
    required String location,
    required String number,
    required List<StandalonePurchaseLine> lines,
  }) async {
    if (lines.isEmpty) {
      throw const FormatException('At least one purchase line is required.');
    }
    return db.transaction(() async {
      final result = <String>[], groupId = id();
      if (await db
              .customSelect(
                'SELECT id FROM local_standalone_purchase_groups WHERE supplier_id=? AND number=?',
                variables: [
                  Variable<String>(supplier),
                  Variable<String>(number),
                ],
              )
              .getSingleOrNull() !=
          null) {
        throw StateError('Supplier receipt number already exists.');
      }
      var total = FixedDecimal.zero;
      for (var i = 0; i < lines.length; i++) {
        final line = lines[i];
        final invoice = await receive(
          medicine: line.medicine,
          supplier: supplier,
          location: location,
          number: '$number-${i + 1}',
          lot: line.lot,
          quantity: line.quantity,
          cost: line.cost,
          price: line.price,
          expiry: line.expiry,
        );
        result.add(invoice);
        final quantity = amount(line.quantity, positive: true);
        final cost = amount(line.cost, positive: true);
        final lineTotal = quantity.multiply(cost);
        total += lineTotal;
        await db.customStatement(
          'INSERT INTO local_standalone_purchase_lines(id,group_id,invoice_id,medicine_id,lot,quantity,unit_cost,sale_price,expiry,line_total) VALUES(?,?,?,?,?,?,?,?,?,?)',
          [
            id(),
            groupId,
            invoice,
            line.medicine,
            normalizeLot(line.lot),
            quantity.toString(),
            cost.toString(),
            amount(line.price, positive: true).toString(),
            line.expiry,
            lineTotal.toString(),
          ],
        );
      }
      await db.customStatement(
        'INSERT INTO local_standalone_purchase_groups(id,supplier_id,location_id,number,line_count,total,created_at) VALUES(?,?,?,?,?,?,?)',
        [
          groupId,
          supplier,
          location,
          number,
          lines.length,
          total.toString(),
          stamp(clock()),
        ],
      );
      return result;
    });
  }

  FixedDecimal amount(String raw, {bool positive = false}) {
    final value = FixedDecimal.parse(raw);
    if (value.isNegative ||
        (positive && !value.isPositive) ||
        value.compareTo(FixedDecimal.parse('999999999999')) > 0) {
      throw const FormatException('Amount is out of range.');
    }
    return value;
  }

  Future<T> _transaction<T>(
    List<String> permissions,
    Future<T> Function(DateTime now, String day) action,
  ) async {
    if (!user.standalone || !permissions.every(user.permissions.contains)) {
      throw StateError('Standalone operation permission denied.');
    }
    await authorize();
    return db.transaction(() async {
      await ledger.assertAuthority(StandaloneLedger.identity(user));
      final now = clock();
      return action(now, StandaloneLedger.date(now));
    });
  }

  Future<void> setWalkInAdjustmentEnabled(bool enabled) =>
      _transaction(['settings.manage'], (now, day) async {
        await db.customStatement(
          'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',
          [
            OfflinePosCheckoutService.walkInPolicyKey,
            enabled ? 'true' : 'false',
            stamp(now),
          ],
        );
      });

  Future<void> initialize() async {
    if (!user.standalone) throw StateError('Standalone enrollment required.');
    await authorize();
    await db.transaction(() async {
      final existing = await db
          .customSelect(
            "SELECT value FROM app_metadata WHERE key='standalone.identity'",
          )
          .getSingleOrNull();
      if (existing != null) {
        await ledger.assertAuthority(StandaloneLedger.identity(user));
        return;
      }
      for (final table in [
        'local_sales',
        'local_medicines',
        'local_inventory_batches',
        'sync_outbox_entries',
      ]) {
        if ((await db
                    .customSelect('SELECT COUNT(*) AS n FROM $table')
                    .getSingle())
                .read<int>('n') !=
            0) {
          throw StateError('Refusing to convert an existing hybrid database.');
        }
      }
      final now = clock();
      await db.customStatement(
        "INSERT INTO app_metadata(key,value,updated_at) VALUES('standalone.identity',?,?)",
        [StandaloneLedger.identity(user), stamp(now)],
      );
      await db.customStatement(
        "INSERT INTO local_stock_locations(id,branch_id,code,name,kind,is_active,is_deleted,server_updated_at) VALUES (?,?,'MAIN','Main store','store',1,0,?)",
        [id(), 'standalone', stamp(now)],
      );
      for (final stream in [
        'sales',
        'purchase_invoices',
        'supplier_payments',
        'customer_settlements',
        'daily_closings',
        'cashier_shifts',
      ]) {
        await db.customStatement(
          'INSERT INTO app_metadata(key,value,updated_at) VALUES (?, ?, ?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at',
          ['finance.complete.v1:$stream', '1', stamp(now)],
        );
      }
    });
  }

  Future<QueryRow> _one(String sql, List<String> args) async {
    final row = await db
        .customSelect(sql, variables: args.map(Variable<String>.new).toList())
        .getSingleOrNull();
    if (row == null) {
      throw StateError('The selected record is no longer available.');
    }
    return row;
  }

  Future<void> _location(String location) => _one(
    'SELECT id FROM local_stock_locations WHERE id=? AND is_active=1 AND is_deleted=0',
    [location],
  );
  Future<String> addLocation(String code, String name) =>
      _transaction(['inventory.manage'], (now, day) async {
        final c = requiredText(code, max: 60).toUpperCase();
        if (await db
                .customSelect(
                  'SELECT id FROM local_stock_locations WHERE code=?',
                  variables: [Variable<String>(c)],
                )
                .getSingleOrNull() !=
            null) {
          throw StateError('Location code already exists.');
        }
        final key = id();
        await db.customStatement(
          "INSERT INTO local_stock_locations(id,branch_id,code,name,kind,is_active,is_deleted,server_updated_at) VALUES (?, ?, ?, ?, 'store',1,0,?)",
          [key, 'standalone', c, requiredText(name), stamp(now)],
        );
        return key;
      });

  Future<String> addMedicine({
    required String code,
    required String brand,
    required String unit,
    String generic = '',
    String barcode = '',
    String strength = '',
  }) => _transaction(['inventory.manage'], (now, day) async {
    final c = requiredText(code, max: 80).toUpperCase();
    final bar = barcode.trim();
    if (await db
            .customSelect(
              "SELECT id FROM local_medicines WHERE medicine_code=? OR (?<>'' AND barcode=?)",
              variables: [
                Variable<String>(c),
                Variable<String>(bar),
                Variable<String>(bar),
              ],
            )
            .getSingleOrNull() !=
        null) {
      throw StateError('Medicine code or barcode already exists.');
    }
    final key = id();
    await db.customStatement(
      "INSERT INTO local_medicines(id,medicine_code,brand_name,generic_name,barcode,strength,sale_unit,is_active,is_deleted,server_updated_at) VALUES (?,?,?,?,?,?,?,1,0,?)",
      [
        key,
        c,
        requiredText(brand),
        generic.trim(),
        bar.isEmpty ? null : bar,
        strength.trim(),
        requiredText(unit, max: 40),
        stamp(now),
      ],
    );
    return key;
  });

  String medicineCsvTemplate() =>
      StandaloneCsv.encode([StandaloneCsv.medicineColumns]);

  Future<String> inventoryCsvTemplate() async {
    if (!user.standalone || !user.permissions.contains('inventory.manage')) {
      throw StateError('Inventory permission denied.');
    }
    await authorize();
    await ledger.assertAuthority(StandaloneLedger.identity(user));
    final rows = await db
        .customSelect(
          'SELECT id,medicine_code,brand_name FROM local_medicines WHERE is_active=1 AND is_deleted=0 ORDER BY brand_name,medicine_code,id',
        )
        .get();
    return StandaloneCsv.encode([
      StandaloneCsv.inventoryColumns,
      for (final row in rows)
        [
          row.read<String>('id'),
          row.read<String>('medicine_code'),
          row.read<String>('brand_name'),
          '',
          '',
          '',
          '',
          '',
        ],
    ]);
  }

  Future<int> importMedicineCsv(
    String input,
  ) => _transaction(['inventory.manage'], (now, day) async {
    final rows = StandaloneCsv.decode(input, ['medicine_code', 'brand_name']);
    final seen = <String>{};
    for (var i = 0; i < rows.length; i++) {
      final row = rows[i];
      try {
        final code = requiredText(row['medicine_code']!, max: 80).toUpperCase();
        if (!seen.add(code)) throw StateError('Duplicate medicine code.');
        await addMedicine(
          code: code,
          brand: row['brand_name']!,
          unit: (row['sale_unit'] ?? '').isEmpty ? 'unit' : row['sale_unit']!,
          generic: row['generic_name'] ?? '',
          barcode: row['barcode'] ?? '',
          strength: row['strength'] ?? '',
        );
      } catch (e) {
        throw StateError('CSV row ${i + 2}: $e');
      }
    }
    return rows.length;
  });

  Future<int> importInventoryCsv(String input, String location) =>
      _transaction(['inventory.manage', 'accounting.manage'], (now, day) async {
        await _location(location);
        await ledger.assertOpenDay(location, day);
        final rows = StandaloneCsv.decode(input, [
          'medicine_id',
          'medicine_code',
          'quantity',
          'purchase_cost',
          'sale_price',
          'expiry_date',
        ]);
        var imported = 0;
        final seen = <String>{};
        for (var i = 0; i < rows.length; i++) {
          final row = rows[i];
          try {
            final fields = [
              'batch_number',
              'expiry_date',
              'quantity',
              'purchase_cost',
              'sale_price',
            ];
            if (fields.every((field) => (row[field] ?? '').isEmpty)) continue;
            final medicine = await _one(
              'SELECT id,medicine_code FROM local_medicines WHERE id=? AND is_active=1 AND is_deleted=0',
              [row['medicine_id']!],
            );
            final code = medicine.read<String>('medicine_code');
            if (row['medicine_code'] != code &&
                row['medicine_code'] != "'$code") {
              throw StateError('Medicine identity and code differ.');
            }
            final qty = amount(row['quantity']!, positive: true);
            final cost = amount(row['purchase_cost']!);
            final price = amount(row['sale_price']!, positive: true);
            final lot = normalizeLot(row['batch_number'] ?? '');
            final expiry = row['expiry_date']!;
            final expires = DateTime.tryParse(expiry);
            if (expires == null ||
                StandaloneLedger.date(expires) != expiry ||
                expiry.compareTo(day) < 0) {
              throw const FormatException(
                'Use a valid non-expired YYYY-MM-DD date.',
              );
            }
            final med = medicine.read<String>('id');
            final identity = jsonEncode([
              location,
              med,
              lot,
              expiry,
              qty.toString(),
              cost.toString(),
              price.toString(),
            ]);
            final key = 'inventory.csv.v1:$identity';
            if (!seen.add(key)) throw StateError('Duplicate inventory row.');
            if (await db
                    .customSelect(
                      'SELECT key FROM app_metadata WHERE key=?',
                      variables: [Variable<String>(key)],
                    )
                    .getSingleOrNull() !=
                null) {
              continue;
            }
            final batch = id();
            final value = qty.multiply(cost);
            await db.customStatement(
              "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,expires_at,available_quantity,sale_price,purchase_cost,status,is_deleted,server_created_at,server_updated_at) VALUES (?,?,?,?,?,?,?,?,'active',0,?,?)",
              [
                batch,
                med,
                location,
                lot,
                stamp(expires),
                qty.toString(),
                price.toString(),
                cost.toString(),
                stamp(now),
                stamp(now),
              ],
            );
            await ledger.movement(
              batch: batch,
              medicine: med,
              location: location,
              type: 'opening_stock',
              delta: qty,
              after: qty,
              source: batch,
              now: now,
            );
            if (value.isPositive) {
              await ledger.post(
                id: batch,
                type: 'opening_stock',
                day: day,
                location: location,
                actor: actor,
                now: now,
                reason: 'CSV opening stock',
                postings: [
                  StandalonePosting('inventory', value),
                  StandalonePosting(
                    'opening_balance_equity',
                    value,
                    credit: true,
                  ),
                ],
              );
            }
            await db.customStatement(
              'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?)',
              [key, batch, stamp(now)],
            );
            imported++;
          } catch (e) {
            throw StateError('CSV row ${i + 2}: $e');
          }
        }
        return imported;
      });

  Future<String> addCustomer(String name, String phone, String creditLimit) =>
      _transaction(['customers.manage'], (now, day) async {
        final key = id();
        final limit = amount(creditLimit);
        await db.customStatement(
          "INSERT INTO local_customers(id,name,phone,balance,is_deleted,server_updated_at) VALUES (?,?,?,'0.0000',0,?)",
          [key, requiredText(name), phone.trim(), stamp(now)],
        );
        await db.customStatement(
          'INSERT INTO local_customer_finance(id,credit_limit,server_updated_at) VALUES(?,?,?)',
          [key, limit.toString(), stamp(now)],
        );
        return key;
      });

  Future<String> addSupplier(String code, String name, String phone) =>
      _transaction(['purchases.manage'], (now, day) async {
        final c = requiredText(code, max: 60).toUpperCase();
        if (await db
                .customSelect(
                  'SELECT id FROM local_suppliers WHERE code=?',
                  variables: [Variable<String>(c)],
                )
                .getSingleOrNull() !=
            null) {
          throw StateError('Supplier code already exists.');
        }
        final key = id();
        await db.customStatement(
          'INSERT INTO local_suppliers(id,code,name,phone,is_active,is_deleted,server_updated_at) VALUES (?,?,?,?,1,0,?)',
          [key, c, requiredText(name), phone.trim(), stamp(now)],
        );
        return key;
      });

  Future<String> receive({
    required String medicine,
    required String supplier,
    required String location,
    required String number,
    required String lot,
    required String quantity,
    required String cost,
    required String price,
    required String expiry,
  }) => _transaction(
    ['purchases.manage', 'inventory.manage', 'accounting.manage'],
    (now, day) async {
      await _location(location);
      await ledger.assertOpenDay(location, day);
      await _one(
        'SELECT id FROM local_medicines WHERE id=? AND is_active=1 AND is_deleted=0',
        [medicine],
      );
      await _one(
        'SELECT id FROM local_suppliers WHERE id=? AND is_active=1 AND is_deleted=0',
        [supplier],
      );
      final invoiceNo = requiredText(number, max: 80);
      if (await db
              .customSelect(
                'SELECT id FROM local_finance_invoices WHERE supplier_id=? AND number=?',
                variables: [
                  Variable<String>(supplier),
                  Variable<String>(invoiceNo),
                ],
              )
              .getSingleOrNull() !=
          null) {
        throw StateError('Supplier invoice number already exists.');
      }
      final expires = DateTime.tryParse(expiry);
      if (expires == null ||
          StandaloneLedger.date(expires) != expiry ||
          expiry.compareTo(day) < 0) {
        throw const FormatException('Use a valid non-expired YYYY-MM-DD date.');
      }
      final qty = amount(quantity, positive: true),
          unitCost = amount(cost, positive: true),
          salePrice = amount(price, positive: true);
      final total = qty.multiply(unitCost);
      if (!total.isPositive) {
        throw const FormatException('Receipt value rounds to zero.');
      }
      final receipt = id(), invoice = id(), batch = id();
      await db.customStatement(
        "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,expires_at,available_quantity,sale_price,purchase_cost,status,is_deleted,server_created_at,server_updated_at) VALUES (?,?,?,?,?,?,?,?,'active',0,?,?)",
        [
          batch,
          medicine,
          location,
          normalizeLot(lot),
          stamp(expires),
          qty.toString(),
          salePrice.toString(),
          unitCost.toString(),
          stamp(now),
          stamp(now),
        ],
      );
      await db.customStatement(
        "INSERT INTO local_finance_invoices(id,supplier_id,number,invoice_date,due_date,status,currency,total,paid,due,is_deleted,server_updated_at) VALUES (?,?,?,?,?,'open','AFN',?,'0.0000',?,0,?)",
        [
          invoice,
          supplier,
          invoiceNo,
          day,
          day,
          total.toString(),
          total.toString(),
          stamp(now),
        ],
      );
      for (final pair in [('invoice', invoice), ('batch', batch)]) {
        await db.customStatement(
          'INSERT INTO local_return_provenance(kind,id,supplier_id,receipt_id,server_updated_at) VALUES(?,?,?,?,?)',
          [pair.$1, pair.$2, supplier, receipt, stamp(now)],
        );
      }
      await ledger.movement(
        batch: batch,
        medicine: medicine,
        location: location,
        type: 'receipt',
        delta: qty,
        after: qty,
        source: receipt,
        now: now,
      );
      await ledger.post(
        id: invoice,
        type: 'purchase_invoice',
        day: day,
        location: location,
        actor: actor,
        now: now,
        postings: [
          StandalonePosting('inventory', total),
          StandalonePosting(
            'accounts_payable',
            total,
            credit: true,
            party: supplier,
          ),
        ],
      );
      return invoice;
    },
  );

  Future<String> pay({
    required bool supplier,
    required String invoice,
    required String location,
    required String method,
    required String value,
  }) => _transaction(
    ['accounting.manage', supplier ? 'purchases.pay' : 'customers.manage'],
    (now, day) async {
      await _location(location);
      await ledger.assertOpenDay(
        location,
        day,
        requireShift: method == 'cash',
        actor: actor,
      );
      final account = StandaloneLedger.paymentAccount(method);
      final table = supplier ? 'local_finance_invoices' : 'local_finance_sales';
      final partyColumn = supplier ? 'supplier_id' : 'customer_id';
      final row = await _one(
        "SELECT $partyColumn AS party,paid,due FROM $table WHERE id=? AND is_deleted=0 AND status NOT IN ('cancelled','draft') AND currency='AFN'",
        [invoice],
      );
      final party = row.readNullable<String>('party');
      if (party == null) throw StateError('Payment requires an account party.');
      final payment = amount(value, positive: true),
          due = FixedDecimal.parse(row.read<String>('due'));
      if (payment.compareTo(due) > 0) {
        throw StateError('Payment exceeds outstanding balance.');
      }
      if (!supplier) {
        final sale = await _one(
          'SELECT location_id FROM local_report_sale_details WHERE id=?',
          [invoice],
        );
        if (sale.readNullable<String>('location_id') != location) {
          throw StateError(
            'Customer payment must use the original sale location.',
          );
        }
      }
      if (supplier && method == 'cash') {
        await _requireCash(location, day, payment);
      }
      final key = id(),
          remaining = due - payment,
          paid = FixedDecimal.parse(row.read<String>('paid')) + payment;
      await db.customStatement(
        "UPDATE $table SET paid=?,due=?,server_updated_at=?${supplier ? ',status=?' : ''} WHERE id=?",
        [
          paid.toString(),
          remaining.toString(),
          stamp(now),
          if (supplier) remaining.isZero ? 'paid' : 'partially_paid',
          invoice,
        ],
      );
      if (!supplier) {
        await _refreshCustomerBalance(party, now);
        await db.customStatement(
          'UPDATE local_report_sale_details SET server_updated_at=? WHERE id=?',
          [stamp(now), invoice],
        );
      }
      if (supplier) {
        await db.customStatement(
          "INSERT INTO local_finance_supplier_payments(id,supplier_id,invoice_id,number,amount,currency,method,paid_at,is_deleted,server_updated_at) VALUES (?,?,?,?,?,'AFN',?,?,0,?)",
          [
            key,
            party,
            invoice,
            'PAY-${key.substring(0, 8).toUpperCase()}',
            payment.toString(),
            method,
            now.toIso8601String(),
            stamp(now),
          ],
        );
      } else {
        await db.customStatement(
          "INSERT INTO local_finance_customer_payments(id,customer_id,invoice_id,amount,currency,method,paid_at,is_deleted,server_updated_at) VALUES (?,?,?,?,'AFN',?,?,0,?)",
          [
            key,
            party,
            invoice,
            payment.toString(),
            method,
            now.toIso8601String(),
            stamp(now),
          ],
        );
      }
      await db.customStatement(
        'INSERT INTO local_standalone_payment_details(id,kind,invoice_id,party_id,location_id,amount,method) VALUES(?,?,?,?,?,?,?)',
        [
          key,
          supplier ? 'supplier' : 'customer',
          invoice,
          party,
          location,
          payment.toString(),
          method,
        ],
      );
      await ledger.post(
        id: key,
        type: 'account_payment',
        day: day,
        location: location,
        actor: actor,
        now: now,
        postings: supplier
            ? [
                StandalonePosting('accounts_payable', payment, party: party),
                StandalonePosting(account, payment, credit: true),
              ]
            : [
                StandalonePosting(account, payment),
                StandalonePosting(
                  'accounts_receivable',
                  payment,
                  credit: true,
                  party: party,
                ),
              ],
      );
      return key;
    },
  );

  Future<void> reverse(
    String paymentId,
    String reason,
  ) => _transaction(['accounting.manage'], (now, day) async {
    final p = await _one(
      'SELECT * FROM local_standalone_payment_details WHERE id=? AND reversed=0',
      [paymentId],
    );
    final supplier = p.read<String>('kind') == 'supplier';
    final location = p.read<String>('location_id'),
        method = p.read<String>('method'),
        invoice = p.read<String>('invoice_id'),
        party = p.read<String>('party_id');
    await ledger.assertOpenDay(
      location,
      day,
      requireShift: method == 'cash',
      actor: actor,
    );
    final table = supplier ? 'local_finance_invoices' : 'local_finance_sales';
    final row = await _one(
      "SELECT paid,due FROM $table WHERE id=? AND is_deleted=0 AND status NOT IN ('cancelled','draft')",
      [invoice],
    );
    final value = FixedDecimal.parse(p.read<String>('amount'));
    if (!supplier && method == 'cash') await _requireCash(location, day, value);
    final paid = FixedDecimal.parse(row.read<String>('paid')) - value,
        due = FixedDecimal.parse(row.read<String>('due')) + value;
    if (paid.isNegative) {
      throw StateError('Payment reversal requires reconciliation.');
    }
    await db.customStatement(
      "UPDATE $table SET paid=?,due=?,server_updated_at=?${supplier ? ',status=?' : ''} WHERE id=?",
      [
        paid.toString(),
        due.toString(),
        stamp(now),
        if (supplier) paid.isZero ? 'open' : 'partially_paid',
        invoice,
      ],
    );
    if (!supplier) {
      await _refreshCustomerBalance(party, now);
      await db.customStatement(
        'UPDATE local_report_sale_details SET server_updated_at=? WHERE id=?',
        [stamp(now), invoice],
      );
    }
    final paymentTable = supplier
        ? 'local_finance_supplier_payments'
        : 'local_finance_customer_payments';
    await db.customStatement(
      'UPDATE $paymentTable SET is_deleted=1,server_updated_at=? WHERE id=?',
      [stamp(now), paymentId],
    );
    await db.customStatement(
      'UPDATE local_standalone_payment_details SET reversed=1 WHERE id=?',
      [paymentId],
    );
    final account = StandaloneLedger.paymentAccount(method);
    await ledger.post(
      id: 'reverse:$paymentId',
      type: 'payment_reversal',
      day: day,
      location: location,
      actor: actor,
      now: now,
      reason: requiredText(reason),
      postings: supplier
          ? [
              StandalonePosting(account, value),
              StandalonePosting(
                'accounts_payable',
                value,
                credit: true,
                party: party,
              ),
            ]
          : [
              StandalonePosting('accounts_receivable', value, party: party),
              StandalonePosting(account, value, credit: true),
            ],
    );
  });

  Future<void> _refreshCustomerBalance(String customer, DateTime now) async {
    final rows = await db
        .customSelect(
          "SELECT due FROM local_finance_sales WHERE customer_id=? AND status='completed' AND is_deleted=0",
          variables: [Variable<String>(customer)],
        )
        .get();
    final due = rows.fold<FixedDecimal>(
      FixedDecimal.zero,
      (sum, r) => sum + FixedDecimal.parse(r.read<String>('due')),
    );
    await db.customStatement(
      'UPDATE local_customers SET balance=?,server_updated_at=? WHERE id=?',
      [due.toString(), stamp(now), customer],
    );
  }

  Future<QueryRow> _batch(String batch) => _one(
    'SELECT * FROM local_inventory_batches WHERE id=? AND is_deleted=0',
    [batch],
  );
  Future<void> _deduct(QueryRow b, FixedDecimal qty, DateTime now) async {
    final available = FixedDecimal.parse(b.read<String>('available_quantity'));
    if (qty.compareTo(available) > 0 ||
        b.read<String>('status') == 'recalled') {
      throw StateError('Selected batch stock is unavailable.');
    }
    await db.customStatement(
      'UPDATE local_inventory_batches SET available_quantity=?,server_updated_at=? WHERE id=?',
      [(available - qty).toString(), stamp(now), b.read<String>('id')],
    );
  }

  Future<String> transfer(
    String batch,
    String destination,
    String quantity,
    String reason,
  ) => _transaction(['inventory.manage', 'inventory.adjust'], (now, day) async {
    final b = await _batch(batch);
    final source = b.read<String>('stock_location_id');
    await _location(destination);
    if (source == destination ||
        b.read<String>('status') != 'active' ||
        (b.readNullable<int>('expires_at') ?? 9223372036854775807) <
            stamp(DateTime(now.year, now.month, now.day))) {
      throw StateError(
        'Transfer requires a different location and sellable stock.',
      );
    }
    await ledger.assertOpenDay(source, day);
    await ledger.assertOpenDay(destination, day);
    final qty = amount(quantity, positive: true),
        available = FixedDecimal.parse(b.read<String>('available_quantity'));
    await _deduct(b, qty, now);
    final target = id(), key = id(), medicine = b.read<String>('medicine_id');
    await db.customStatement(
      "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,expires_at,available_quantity,sale_price,purchase_cost,status,is_deleted,server_created_at,server_updated_at) VALUES (?,?,?,?,?,?,?,?,'active',0,?,?)",
      [
        target,
        medicine,
        destination,
        b.read<String>('batch_number'),
        b.readNullable<int>('expires_at'),
        qty.toString(),
        b.read<String>('sale_price'),
        b.read<String>('purchase_cost'),
        stamp(now),
        stamp(now),
      ],
    );
    await db.customStatement(
      "INSERT INTO local_return_provenance(kind,id,supplier_id,receipt_id,server_updated_at) SELECT 'batch',?,supplier_id,receipt_id,? FROM local_return_provenance WHERE kind='batch' AND id=?",
      [target, stamp(now), batch],
    );
    await ledger.movement(
      batch: batch,
      medicine: medicine,
      location: source,
      type: 'transfer_out',
      delta: FixedDecimal.zero - qty,
      after: available - qty,
      source: key,
      now: now,
    );
    await ledger.movement(
      batch: target,
      medicine: medicine,
      location: destination,
      type: 'transfer_in',
      delta: qty,
      after: qty,
      source: key,
      now: now,
    );
    final value = qty.multiply(
      FixedDecimal.parse(b.read<String>('purchase_cost')),
    );
    await ledger.post(
      id: key,
      type: 'stock_transfer',
      day: day,
      location: source,
      actor: actor,
      now: now,
      reason: requiredText(reason),
      postings: [
        StandalonePosting('inventory', value, location: destination),
        StandalonePosting('inventory', value, credit: true),
      ],
    );
    return target;
  });

  /// Replace a pristine unpaid single-line receipt in one transaction.
  /// Grouped receipts must be corrected as a whole, not as individual invoices.
  Future<String> correctReceipt({
    required String invoice,
    required String replacementNumber,
    required String lot,
    required String quantity,
    required String cost,
    required String price,
    required String expiry,
    required String reason,
  }) => _correctReceipt(
    invoice: invoice,
    replacementNumber: replacementNumber,
    lot: lot,
    quantity: quantity,
    cost: cost,
    price: price,
    expiry: expiry,
    reason: reason,
  );

  Future<String> _correctReceipt({
    required String invoice,
    required String replacementNumber,
    required String lot,
    required String quantity,
    required String cost,
    required String price,
    required String expiry,
    required String reason,
    String? groupId,
    String? expectedLocation,
    String? expectedSupplier,
    String? expectedMedicine,
  }) => _transaction(
    [
      'purchases.manage',
      'inventory.manage',
      'inventory.adjust',
      'accounting.manage',
    ],
    (now, day) async {
      final number = requiredText(replacementNumber, max: 80);
      final explanation = requiredText(reason);
      final key = 'purchase.correction.v1:$invoice';
      final fingerprint = jsonEncode([
        actor,
        number,
        normalizeLot(lot),
        amount(quantity, positive: true).toString(),
        amount(cost, positive: true).toString(),
        amount(price, positive: true).toString(),
        expiry,
        explanation,
        groupId,
      ]);
      final saved = await db
          .customSelect(
            'SELECT value FROM app_metadata WHERE key=?',
            variables: [Variable<String>(key)],
          )
          .getSingleOrNull();
      if (saved != null) {
        final record =
            jsonDecode(saved.read<String>('value')) as Map<String, dynamic>;
        if (record['request'] != fingerprint) {
          throw StateError(
            'This receipt has already been corrected with different details.',
          );
        }
        return record['replacement'] as String;
      }
      final membership = await db
          .customSelect(
            'SELECT group_id FROM local_standalone_purchase_lines WHERE invoice_id=?',
            variables: [Variable<String>(invoice)],
          )
          .getSingleOrNull();
      if (membership?.read<String>('group_id') != groupId) {
        throw StateError('Grouped receipts require a whole-group correction.');
      }
      final original = await _one(
        """SELECT f.*,p.receipt_id FROM local_finance_invoices f
        JOIN local_return_provenance p ON p.kind='invoice' AND p.id=f.id AND p.supplier_id=f.supplier_id
        WHERE f.id=? AND f.is_deleted=0 AND f.currency='AFN' AND f.status='open'""",
        [invoice],
      );
      final total = FixedDecimal.parse(original.read<String>('total'));
      if (!total.isPositive ||
          !FixedDecimal.parse(original.read<String>('paid')).isZero ||
          FixedDecimal.parse(original.read<String>('due')) != total) {
        throw StateError('Only an unpaid reconciled receipt can be corrected.');
      }
      if ((await db
              .customSelect(
                'SELECT id FROM local_finance_supplier_payments WHERE invoice_id=?',
                variables: [Variable<String>(invoice)],
              )
              .get())
          .isNotEmpty) {
        throw StateError(
          'Receipt payment history requires supplier-return processing.',
        );
      }
      final receipt = original.read<String>('receipt_id');
      final supplier = original.read<String>('supplier_id');
      final provenance = await db
          .customSelect(
            "SELECT id FROM local_return_provenance WHERE kind='batch' AND receipt_id=? AND supplier_id=?",
            variables: [Variable<String>(receipt), Variable<String>(supplier)],
          )
          .get();
      if (provenance.length != 1) {
        throw StateError(
          'Mixed or transferred stock cannot be fully corrected.',
        );
      }
      final batch = provenance.single.read<String>('id');
      final b = await _batch(batch);
      final location = b.read<String>('stock_location_id');
      final medicine = b.read<String>('medicine_id');
      if ((expectedLocation != null && expectedLocation != location) ||
          (expectedSupplier != null && expectedSupplier != supplier) ||
          (expectedMedicine != null && expectedMedicine != medicine)) {
        throw StateError('Original group provenance requires reconciliation.');
      }
      await _location(location);
      await ledger.assertOpenDay(location, day);
      final movements = await db
          .customSelect(
            'SELECT * FROM local_stock_movement_history WHERE batch_id=?',
            variables: [Variable<String>(batch)],
          )
          .get();
      if (movements.length != 1) {
        throw StateError(
          'Sold, adjusted or returned stock cannot be fully corrected.',
        );
      }
      final movement = movements.single;
      final qty = FixedDecimal.parse(movement.read<String>('delta'));
      if (movement.read<String>('type') != 'receipt' ||
          movement.read<String>('source_id') != receipt ||
          movement.read<String>('location_id') != location ||
          movement.read<String>('medicine_id') != medicine ||
          !qty.isPositive ||
          qty != FixedDecimal.parse(b.read<String>('available_quantity')) ||
          qty.multiply(FixedDecimal.parse(b.read<String>('purchase_cost'))) !=
              total) {
        throw StateError('Original receipt valuation requires reconciliation.');
      }
      final journal = await db
          .customSelect(
            "SELECT * FROM local_standalone_journal WHERE entry_id=? AND source_type='purchase_invoice'",
            variables: [Variable<String>(invoice)],
          )
          .get();
      FixedDecimal net(String account, bool credit) => journal
          .where(
            (row) =>
                row.read<String>('account') == account &&
                row.read<String>('location_id') == location &&
                (account != 'accounts_payable' ||
                    row.readNullable<String>('counterparty_id') == supplier),
          )
          .fold(
            FixedDecimal.zero,
            (sum, row) =>
                sum +
                FixedDecimal.parse(
                  row.read<String>(credit ? 'credit' : 'debit'),
                ) -
                FixedDecimal.parse(
                  row.read<String>(credit ? 'debit' : 'credit'),
                ),
          );
      if (journal.length != 2 ||
          net('inventory', false) != total ||
          net('accounts_payable', true) != total) {
        throw StateError('Original purchase journal requires reconciliation.');
      }
      final correction = id();
      await _deduct(b, qty, now);
      await ledger.movement(
        batch: batch,
        medicine: medicine,
        location: location,
        type: 'purchase_correction',
        delta: FixedDecimal.zero - qty,
        after: FixedDecimal.zero,
        source: correction,
        now: now,
      );
      await ledger.post(
        id: correction,
        type: 'purchase_correction',
        day: day,
        location: location,
        actor: actor,
        now: now,
        reason: '$explanation · Invoice $invoice',
        postings: [
          StandalonePosting('accounts_payable', total, party: supplier),
          StandalonePosting('inventory', total, credit: true),
        ],
      );
      await db.customStatement(
        "UPDATE local_finance_invoices SET status='cancelled',due='0.0000',server_updated_at=? WHERE id=?",
        [stamp(now), invoice],
      );
      final replacement = await receive(
        medicine: medicine,
        supplier: supplier,
        location: location,
        number: number,
        lot: lot,
        quantity: quantity,
        cost: cost,
        price: price,
        expiry: expiry,
      );
      await db.customStatement(
        'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?)',
        [
          key,
          jsonEncode({
            'request': fingerprint,
            'replacement': replacement,
            'correction': correction,
            'originalReceipt': receipt,
          }),
          stamp(now),
        ],
      );
      return replacement;
    },
  );

  Future<String> groupedCorrectionTemplate(String group) async {
    if (!user.standalone || !user.permissions.contains('purchases.manage')) {
      throw StateError('Purchase permission denied.');
    }
    await authorize();
    await ledger.assertAuthority(StandaloneLedger.identity(user));
    final rows = await db
        .customSelect(
          'SELECT l.invoice_id,l.medicine_id,m.brand_name,l.lot,l.quantity,l.unit_cost,l.sale_price,l.expiry FROM local_standalone_purchase_lines l JOIN local_medicines m ON m.id=l.medicine_id WHERE l.group_id=? ORDER BY l.id',
          variables: [Variable<String>(group)],
        )
        .get();
    if (rows.isEmpty) throw StateError('Original purchase group not found.');
    return StandaloneCsv.encode([
      [
        'invoice_id',
        'medicine_id',
        'brand_name',
        'batch_number',
        'quantity',
        'purchase_cost',
        'sale_price',
        'expiry_date',
      ],
      for (final row in rows)
        [
          row.read<String>('invoice_id'),
          row.read<String>('medicine_id'),
          row.read<String>('brand_name'),
          row.read<String>('lot'),
          row.read<String>('quantity'),
          row.read<String>('unit_cost'),
          row.read<String>('sale_price'),
          row.read<String>('expiry'),
        ],
    ]);
  }

  /// All original line reversals and all replacement lines commit together.
  /// Keep original receipt groups immutable, including their recorded totals.
  Future<String> correctPurchaseGroup({
    required String group,
    required String replacementNumber,
    required String csv,
    required String reason,
  }) => _transaction(
    [
      'purchases.manage',
      'inventory.manage',
      'inventory.adjust',
      'accounting.manage',
    ],
    (now, day) async {
      final number = requiredText(replacementNumber, max: 70);
      final explanation = requiredText(reason);
      final rows = StandaloneCsv.decode(csv, [
        'invoice_id',
        'medicine_id',
        'batch_number',
        'quantity',
        'purchase_cost',
        'sale_price',
        'expiry_date',
      ]);
      final byInvoice = <String, Map<String, String>>{};
      for (final row in rows) {
        if (byInvoice.containsKey(row['invoice_id'])) {
          throw StateError('Duplicate original invoice in correction.');
        }
        byInvoice[row['invoice_id']!] = row;
      }
      final keys = byInvoice.keys.toList()..sort();
      final fingerprint = jsonEncode([
        actor,
        number,
        explanation,
        for (final invoice in keys)
          [
            invoice,
            byInvoice[invoice]!['medicine_id'],
            normalizeLot(byInvoice[invoice]!['batch_number']!),
            amount(byInvoice[invoice]!['quantity']!, positive: true).toString(),
            amount(
              byInvoice[invoice]!['purchase_cost']!,
              positive: true,
            ).toString(),
            amount(
              byInvoice[invoice]!['sale_price']!,
              positive: true,
            ).toString(),
            byInvoice[invoice]!['expiry_date'],
          ],
      ]);
      final key = 'purchase.group.correction.v1:$group';
      final saved = await db
          .customSelect(
            'SELECT value FROM app_metadata WHERE key=?',
            variables: [Variable<String>(key)],
          )
          .getSingleOrNull();
      if (saved != null) {
        final record =
            jsonDecode(saved.read<String>('value')) as Map<String, dynamic>;
        if (record['request'] != fingerprint) {
          throw StateError(
            'Purchase group was already corrected with different details.',
          );
        }
        return record['replacement'] as String;
      }
      final original = await _one(
        'SELECT * FROM local_standalone_purchase_groups WHERE id=?',
        [group],
      );
      final supplier = original.read<String>('supplier_id');
      final location = original.read<String>('location_id');
      final lines = await db
          .customSelect(
            'SELECT * FROM local_standalone_purchase_lines WHERE group_id=? ORDER BY id',
            variables: [Variable<String>(group)],
          )
          .get();
      if (lines.isEmpty ||
          lines.length != original.read<int>('line_count') ||
          lines.length != rows.length ||
          lines.any(
            (line) => !byInvoice.containsKey(line.read<String>('invoice_id')),
          )) {
        throw StateError(
          'Correction must contain every original invoice exactly once.',
        );
      }
      if (await db
              .customSelect(
                'SELECT id FROM local_standalone_purchase_groups WHERE supplier_id=? AND number=?',
                variables: [
                  Variable<String>(supplier),
                  Variable<String>(number),
                ],
              )
              .getSingleOrNull() !=
          null) {
        throw StateError('Supplier receipt number already exists.');
      }
      final replacementGroup = id();
      var total = FixedDecimal.zero;
      for (var i = 0; i < lines.length; i++) {
        final source = lines[i];
        final invoice = source.read<String>('invoice_id');
        final row = byInvoice[invoice]!;
        final medicine = source.read<String>('medicine_id');
        if (row['medicine_id'] != medicine) {
          throw StateError(
            'Medicine identity cannot change in this correction.',
          );
        }
        final replacement = await _correctReceipt(
          invoice: invoice,
          replacementNumber: '$number-${i + 1}',
          lot: row['batch_number']!,
          quantity: row['quantity']!,
          cost: row['purchase_cost']!,
          price: row['sale_price']!,
          expiry: row['expiry_date']!,
          reason: explanation,
          groupId: group,
          expectedLocation: location,
          expectedSupplier: supplier,
          expectedMedicine: medicine,
        );
        final qty = amount(row['quantity']!, positive: true);
        final cost = amount(row['purchase_cost']!, positive: true);
        final lineTotal = qty.multiply(cost);
        total += lineTotal;
        await db.customStatement(
          'INSERT INTO local_standalone_purchase_lines(id,group_id,invoice_id,medicine_id,lot,quantity,unit_cost,sale_price,expiry,line_total) VALUES(?,?,?,?,?,?,?,?,?,?)',
          [
            id(),
            replacementGroup,
            replacement,
            medicine,
            normalizeLot(row['batch_number']!),
            qty.toString(),
            cost.toString(),
            amount(row['sale_price']!, positive: true).toString(),
            row['expiry_date'],
            lineTotal.toString(),
          ],
        );
      }
      await db.customStatement(
        'INSERT INTO local_standalone_purchase_groups(id,supplier_id,location_id,number,line_count,total,created_at) VALUES(?,?,?,?,?,?,?)',
        [
          replacementGroup,
          supplier,
          location,
          number,
          lines.length,
          total.toString(),
          stamp(now),
        ],
      );
      await db.customStatement(
        'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?)',
        [
          key,
          jsonEncode({'request': fingerprint, 'replacement': replacementGroup}),
          stamp(now),
        ],
      );
      return replacementGroup;
    },
  );

  Future<void> supplierReturn(
    String batch,
    String invoice,
    String quantity,
    String reason, {
    String? refundMethod,
    String confirmedRefund = '0',
  }) => _transaction(
    ['inventory.adjust', 'purchases.manage', 'accounting.manage'],
    (now, day) async {
      final b = await _batch(batch),
          location = b.read<String>('stock_location_id');
      await ledger.assertOpenDay(location, day);
      final row = await _one(
        """
      SELECT f.supplier_id,f.total,f.paid,f.due,i.receipt_id FROM local_finance_invoices f
      JOIN local_return_provenance i ON i.kind='invoice' AND i.id=f.id
      JOIN local_return_provenance p ON p.kind='batch' AND p.id=? AND p.receipt_id=i.receipt_id AND p.supplier_id=i.supplier_id
      WHERE f.id=? AND f.is_deleted=0 AND f.currency='AFN' AND f.status NOT IN ('cancelled','draft')
      """,
        [batch, invoice],
      );
      // Legacy standalone receipts have one original cost, no bonus or landed
      // charges. Use immutable receipt movements, not remaining stock, as the
      // allocation denominator. Transferred descendant lots share provenance.
      final receipt = row.read<String>('receipt_id');
      final original = await _one(
        "SELECT delta FROM local_stock_movement_history WHERE source_id=? AND type='receipt' AND is_deleted=0",
        [receipt],
      );
      final originalQty = FixedDecimal.parse(original.read<String>('delta'));
      final history = await db
          .customSelect(
            "SELECT m.delta FROM local_stock_movement_history m JOIN local_return_provenance p ON p.kind='batch' AND p.id=m.batch_id WHERE p.receipt_id=? AND m.type='supplier_return' AND m.is_deleted=0",
            variables: [Variable<String>(receipt)],
          )
          .get();
      final returned = history.fold(
        FixedDecimal.zero,
        (sum, movement) =>
            sum - FixedDecimal.parse(movement.read<String>('delta')),
      );
      final qty = amount(quantity, positive: true);
      final components = PurchaseReturnCalculator.calculate(
        received: originalQty,
        bonus: FixedDecimal.zero,
        ordered: originalQty,
        unitCost: FixedDecimal.parse(b.read<String>('purchase_cost')),
        discount: FixedDecimal.zero,
        landed: FixedDecimal.zero,
        alreadyReturned: returned,
        quantity: qty,
        refundableLanded: false,
      );
      final credit = components.supplierCredit;
      if (!credit.isPositive) {
        throw const FormatException('Return value rounds to zero.');
      }
      final total = FixedDecimal.parse(row.read<String>('total'));
      final paid = FixedDecimal.parse(row.read<String>('paid'));
      final due = FixedDecimal.parse(row.read<String>('due'));
      if (total - paid != due) {
        throw StateError('Invoice settlement requires reconciliation.');
      }
      final settlement = PurchaseReturnCalculator.settle(
        total: total,
        paid: paid,
        returned: credit,
      );
      final refund = settlement.excess;
      final confirmation = amount(confirmedRefund);
      if (confirmation != refund) {
        throw StateError(
          'Confirm the actual supplier refund: AFN ${refund.compact}.',
        );
      }
      final refundAccount = refund.isPositive
          ? StandaloneLedger.paymentAccount(refundMethod ?? '')
          : null;
      if (refund.isPositive && refundMethod == 'cash') {
        await ledger.assertOpenDay(
          location,
          day,
          requireShift: true,
          actor: actor,
        );
      }
      await _deduct(b, qty, now);
      final key = id(), party = row.read<String>('supplier_id');
      final unpaidApplied = credit - refund;
      final remaining = settlement.due;
      final revisedTotal = settlement.total;
      final revisedPaid = settlement.paid;
      await db.customStatement(
        'UPDATE local_finance_invoices SET total=?,paid=?,due=?,status=?,server_updated_at=? WHERE id=?',
        [
          revisedTotal.toString(),
          revisedPaid.toString(),
          remaining.toString(),
          remaining.isZero
              ? 'paid'
              : revisedPaid.isZero
              ? 'open'
              : 'partially_paid',
          stamp(now),
          invoice,
        ],
      );
      if (refund.isPositive) {
        await db.customStatement(
          "INSERT INTO local_finance_supplier_payments(id,supplier_id,invoice_id,number,amount,currency,method,paid_at,is_deleted,server_updated_at) VALUES (?,?,?,?,?,'AFN',?,?,0,?)",
          [
            id(),
            party,
            invoice,
            'refund-$key',
            (FixedDecimal.zero - refund).toString(),
            refundMethod,
            stamp(now),
            stamp(now),
          ],
        );
      }
      await ledger.movement(
        batch: batch,
        medicine: b.read<String>('medicine_id'),
        location: location,
        type: 'supplier_return',
        delta: FixedDecimal.zero - qty,
        after: FixedDecimal.parse(b.read<String>('available_quantity')) - qty,
        source: key,
        now: now,
      );
      await ledger.post(
        id: key,
        type: 'supplier_credit_note',
        day: day,
        location: location,
        actor: actor,
        now: now,
        reason: '${requiredText(reason)} · Invoice $invoice',
        postings: [
          StandalonePosting('accounts_payable', unpaidApplied, party: party),
          if (refundAccount != null)
            StandalonePosting(refundAccount, refund, party: party),
          StandalonePosting(
            'inventory',
            components.inventoryValue,
            credit: true,
            party: party,
          ),
        ],
      );
    },
  );

  Future<void> writeOff(String batch, String quantity, String reason) =>
      _transaction(['inventory.adjust', 'accounting.manage'], (now, day) async {
        final b = await _batch(batch),
            location = b.read<String>('stock_location_id');
        await ledger.assertOpenDay(location, day);
        final expiry = b.readNullable<int>('expires_at');
        if (expiry == null ||
            expiry >= stamp(DateTime(now.year, now.month, now.day))) {
          throw StateError('Only expired stock can be written off here.');
        }
        final qty = amount(quantity, positive: true),
            value = qty.multiply(
              FixedDecimal.parse(b.read<String>('purchase_cost')),
            ),
            key = id();
        await _deduct(b, qty, now);
        await ledger.movement(
          batch: batch,
          medicine: b.read<String>('medicine_id'),
          location: location,
          type: 'write_off',
          delta: FixedDecimal.zero - qty,
          after: FixedDecimal.parse(b.read<String>('available_quantity')) - qty,
          source: key,
          now: now,
        );
        await ledger.post(
          id: key,
          type: 'expired_writeoff',
          day: day,
          location: location,
          actor: actor,
          now: now,
          reason: requiredText(reason),
          postings: [
            StandalonePosting('inventory_adjustment', value),
            StandalonePosting('inventory', value, credit: true),
          ],
        );
      });

  Future<void> _requireCash(
    String location,
    String day,
    FixedDecimal amount,
  ) async {
    final shift = await _one(
      "SELECT a.opening FROM local_cashier_shift_cache s JOIN local_standalone_shift_amounts a ON a.id=s.id WHERE s.location_id=? AND s.business_date=? AND s.user_id=? AND s.status='open'",
      [location, day, actor],
    );
    final cash =
        FixedDecimal.parse(shift.read<String>('opening')) +
        await _cash(location, day);
    if (amount.compareTo(cash) > 0) {
      throw StateError('Insufficient counted cash in the local shift.');
    }
  }

  Future<FixedDecimal> _cash(String location, String day) async {
    final rows = await db
        .customSelect(
          "SELECT debit,credit FROM local_standalone_journal WHERE location_id=? AND business_date=? AND account='cash_on_hand' AND source_type<>'closing_variance'",
          variables: [Variable<String>(location), Variable<String>(day)],
        )
        .get();
    return rows.fold<FixedDecimal>(
      FixedDecimal.zero,
      (s, r) =>
          s +
          FixedDecimal.parse(r.read<String>('debit')) -
          FixedDecimal.parse(r.read<String>('credit')),
    );
  }

  Future<String> openShift(String location, String cash) =>
      _transaction(['daily_closing.perform'], (now, day) async {
        await _location(location);
        await ledger.assertOpenDay(location, day);
        final old = await db
            .customSelect(
              "SELECT id FROM local_cashier_shift_cache WHERE user_id=? AND (status='open' OR (location_id=? AND business_date=?))",
              variables: [
                Variable<String>(actor),
                Variable<String>(location),
                Variable<String>(day),
              ],
            )
            .get();
        if (old.isNotEmpty) {
          throw StateError(
            'Close the existing shift; only one shift per location and day is supported.',
          );
        }
        final key = id(), opening = amount(cash);
        await db.customStatement(
          "INSERT INTO local_cashier_shift_cache(id,user_id,location_id,business_date,status,opened_at,is_deleted,server_updated_at) VALUES (?,?,?,?,'open',?,0,?)",
          [key, actor, location, day, now.toIso8601String(), stamp(now)],
        );
        await db.customStatement(
          'INSERT INTO local_standalone_shift_amounts(id,opening,opened_epoch) VALUES(?,?,?)',
          [key, opening.toString(), now.millisecondsSinceEpoch],
        );
        return key;
      });

  Future<FixedDecimal> closeShift(String shift, String cash, String notes) =>
      _transaction(['daily_closing.perform'], (now, day) async {
        final row = await _one(
          "SELECT s.location_id,s.business_date,a.opening FROM local_cashier_shift_cache s JOIN local_standalone_shift_amounts a ON a.id=s.id WHERE s.id=? AND s.user_id=? AND s.status='open'",
          [shift, actor],
        );
        final location = row.read<String>('location_id'),
            businessDay = row.read<String>('business_date');
        final counted = amount(cash),
            expected =
                FixedDecimal.parse(row.read<String>('opening')) +
                await _cash(location, businessDay),
            variance = counted - expected;
        if (!variance.isZero && notes.trim().isEmpty) {
          throw const FormatException('Explain the cash variance.');
        }
        await db.customStatement(
          "UPDATE local_cashier_shift_cache SET status='closed',closed_at=?,server_updated_at=? WHERE id=?",
          [now.toIso8601String(), stamp(now), shift],
        );
        await db.customStatement(
          'UPDATE local_standalone_shift_amounts SET expected=?,counted=?,variance=?,notes=? WHERE id=?',
          [
            expected.toString(),
            counted.toString(),
            variance.toString(),
            notes.trim(),
            shift,
          ],
        );
        return variance;
      });

  Future<FixedDecimal> finalizeDay(
    String location,
    String day,
    String cash,
    String notes,
  ) => _transaction(['daily_closing.perform', 'accounting.manage'], (
    now,
    today,
  ) async {
    await _location(location);
    if (day.compareTo(today) > 0) {
      throw const FormatException('Business date is in the future.');
    }
    await ledger.assertOpenDay(location, day);
    final row = await _one(
      "SELECT a.opening FROM local_cashier_shift_cache s JOIN local_standalone_shift_amounts a ON a.id=s.id WHERE s.location_id=? AND s.business_date=? AND s.status='closed'",
      [location, day],
    );
    final expected =
            FixedDecimal.parse(row.read<String>('opening')) +
            await _cash(location, day),
        counted = amount(cash),
        variance = counted - expected;
    if (!variance.isZero && notes.trim().isEmpty) {
      throw const FormatException('Explain the cash variance.');
    }
    final key = id();
    await db.customStatement(
      "INSERT INTO local_report_closings(id,location_id,business_date,status,expected,counted,variance,is_deleted,server_updated_at) VALUES (?,?,?,'finalized',?,?,?,0,?)",
      [
        key,
        location,
        day,
        expected.toString(),
        counted.toString(),
        variance.toString(),
        stamp(now),
      ],
    );
    final absolute = variance.isNegative
        ? FixedDecimal.zero - variance
        : variance;
    if (!variance.isZero) {
      await ledger.post(
        id: key,
        type: 'closing_variance',
        day: day,
        location: location,
        actor: actor,
        now: now,
        reason: notes.trim(),
        postings: [
          StandalonePosting(
            'cash_on_hand',
            absolute,
            credit: variance.isNegative,
          ),
          StandalonePosting(
            'cash_variance',
            absolute,
            credit: !variance.isNegative,
          ),
        ],
      );
    }
    return variance;
  });
}

class StandalonePurchaseLine {
  const StandalonePurchaseLine({
    required this.medicine,
    required this.lot,
    required this.quantity,
    required this.cost,
    required this.price,
    required this.expiry,
  });
  final String medicine;
  final String lot;
  final String quantity;
  final String cost;
  final String price;
  final String expiry;
}
