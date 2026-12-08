import 'dart:convert';

import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:businessos_pharmacy/features/pos/domain/walk_in_total_allocator.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_ledger.dart';
import 'package:drift/drift.dart';
import 'package:uuid/uuid.dart';

typedef PosTransactionAuthorizer = Future<void> Function();

class OfflinePosCheckoutService {
  OfflinePosCheckoutService(
    this._database, {
    required this.authorizeTransaction,
    this.standaloneAuthority,
    this.authorizeSyncedWalkInAdjustment,
    String Function()? idGenerator,
    DateTime Function()? clock,
  }) : _idGenerator = idGenerator ?? const Uuid().v4,
       _clock = clock ?? DateTime.now;

  static const Set<String> _offlinePaymentMethods = <String>{
    'cash',
    'bank',
    'mobile',
    'credit',
  };

  static const walkInPolicyKey = 'sales.allow_walk_in_total_override';

  static Future<bool> walkInEnabled(PharmacyDatabase database) async {
    final row = await database
        .customSelect(
          'SELECT value FROM app_metadata WHERE key=?',
          variables: [Variable<String>(walkInPolicyKey)],
        )
        .getSingleOrNull();
    return row?.read<String>('value') == 'true';
  }

  final PharmacyDatabase _database;
  final PosTransactionAuthorizer authorizeTransaction;
  final String? standaloneAuthority;
  final Future<bool> Function()? authorizeSyncedWalkInAdjustment;
  final String Function() _idGenerator;
  final DateTime Function() _clock;

  Future<OfflinePosCheckoutResult> checkout(
    OfflinePosCheckoutRequest request,
  ) async {
    await authorizeTransaction();

    if (!request.permissions.contains('pos.sell')) {
      throw const OfflinePosException(
        'This pharmacy user does not have POS sale permission.',
      );
    }
    if (request.cashierUserId.trim().isEmpty) {
      throw const OfflinePosException('A cashier identity is required.');
    }
    if (request.stockLocationId.trim().isEmpty) {
      throw const OfflinePosException('A stock location is required.');
    }
    if (request.lines.isEmpty || request.lines.length > 100) {
      throw const OfflinePosException(
        'An offline sale must contain between 1 and 100 lines.',
      );
    }
    if (request.payments.isEmpty || request.payments.length > 10) {
      throw const OfflinePosException(
        'An offline sale must contain between 1 and 10 payments.',
      );
    }

    final String stockLocationId = request.stockLocationId.trim();
    final String cashierUserId = request.cashierUserId.trim();
    final String? customerId = request.customerId?.trim().isEmpty == true
        ? null
        : request.customerId?.trim();
    final DateTime now = _clock();
    final String businessDate =
        request.businessDate?.trim() ?? _businessDate(now);
    if (!_validBusinessDate(businessDate)) {
      throw const OfflinePosException(
        'Business date must be a valid YYYY-MM-DD date.',
      );
    }
    final String? prescription = request.prescriptionReference?.trim();
    if (prescription != null && prescription.length > 120) {
      throw const OfflinePosException(
        'Prescription references cannot exceed 120 characters.',
      );
    }
    final String saleId = _idGenerator();
    final String idempotencyKey = 'sale:$saleId:completed';

    return _database.transaction(() async {
      if (standaloneAuthority != null) {
        final ledger = StandaloneLedger(_database);
        await ledger.assertAuthority(standaloneAuthority!);
        if (businessDate != StandaloneLedger.date(now)) {
          throw const OfflinePosException(
            "Standalone sales require the current business date.",
          );
        }
        await ledger.assertOpenDay(
          stockLocationId,
          businessDate,
          requireShift: true,
          actor: cashierUserId,
        );
      }
      if (customerId != null) {
        final customer =
            await (_database.select(_database.localCustomers)..where(
                  (table) =>
                      table.id.equals(customerId) &
                      table.isDeleted.equals(false),
                ))
                .getSingleOrNull();
        if (customer == null) {
          throw const OfflinePosException(
            'The selected customer is not available locally.',
          );
        }
      }
      final target = request.walkInTotal == null
          ? null
          : FixedDecimal.parse(request.walkInTotal!);
      if (target != null) {
        final enabled = standaloneAuthority != null
            ? await walkInEnabled(_database)
            : await (authorizeSyncedWalkInAdjustment?.call() ??
                  Future.value(false));
        if (!enabled ||
            customerId != null ||
            !request.permissions.contains('pos.price_override') ||
            request.payments.any(
              (payment) => payment.method.trim() != 'cash',
            )) {
          throw const OfflinePosException(
            'Walk-in total adjustment is not authorized for this sale.',
          );
        }
        if (!target.isPositive ||
            target.compareTo(FixedDecimal.parse('999999999999')) > 0) {
          throw const OfflinePosException('Adjusted total is out of range.');
        }
      }
      FixedDecimal subtotal = FixedDecimal.zero;
      FixedDecimal discountTotal = FixedDecimal.zero;
      final List<Map<String, Object?>> linePayload = <Map<String, Object?>>[];

      for (final OfflinePosLineInput input in request.lines) {
        final medicine =
            await (_database.select(_database.localMedicines)..where(
                  (table) =>
                      table.id.equals(input.medicineId.trim()) &
                      table.isActive.equals(true) &
                      table.isDeleted.equals(false),
                ))
                .getSingleOrNull();

        if (medicine == null) {
          throw const OfflinePosException(
            'One of the selected medicines is no longer available locally.',
          );
        }

        if (standaloneAuthority == null &&
            medicine.prescriptionRequired == null) {
          throw const OfflinePosException(
            'Prescription status is not synchronized. Sync medicine data before selling.',
          );
        }
        if (medicine.prescriptionRequired == true &&
            (prescription == null || prescription.isEmpty)) {
          throw const OfflinePosException(
            'A prescription reference is required for prescription-only medicines.',
          );
        }
        final FixedDecimal quantity = FixedDecimal.parse(input.quantity);
        final FixedDecimal unitPrice = FixedDecimal.parse(input.unitPrice);
        final FixedDecimal discount = FixedDecimal.parse(input.discountAmount);

        if (!quantity.isPositive) {
          throw const OfflinePosException(
            'Sale quantity must be greater than zero.',
          );
        }
        if (unitPrice.isNegative || discount.isNegative) {
          throw const OfflinePosException(
            'Price and discount cannot be negative.',
          );
        }

        final List<_OfflineBatchSnapshot> batches = await _eligibleBatches(
          medicine.id,
          stockLocationId,
          now,
        );
        if (batches.isEmpty) {
          throw const OfflinePosException(
            'No locally cached sellable stock is available for this medicine.',
          );
        }

        final FixedDecimal basePrice = batches.first.salePrice;

        if (unitPrice != basePrice &&
            !request.permissions.contains('pos.price_override')) {
          throw const OfflinePosException(
            'This pharmacy user cannot override the sale price.',
          );
        }

        if (discount.isPositive &&
            !request.permissions.contains('pos.discount')) {
          throw const OfflinePosException(
            'This pharmacy user cannot apply a sale discount.',
          );
        }

        final FixedDecimal lineSubtotal = quantity.multiply(unitPrice);
        if (discount.compareTo(lineSubtotal) > 0) {
          throw const OfflinePosException(
            'A line discount cannot exceed its subtotal.',
          );
        }

        final FixedDecimal lineTotal = lineSubtotal - discount;
        final String lineId = _idGenerator();
        final List<Map<String, Object?>> allocations = await _allocateFefo(
          saleLineId: lineId,
          requestedQuantity: quantity,
          batches: batches,
          now: now,
        );
        if (target != null && standaloneAuthority == null) {
          // The legacy catalog prices a line from one unit price. Do not commit
          // an adjusted sale spanning differently priced batches or manual prices.
          final prices = {
            for (final batch in batches) batch.id: batch.salePrice,
          };
          if (allocations.any(
            (allocation) => prices[allocation['product_batch_id']] != unitPrice,
          )) {
            throw const OfflinePosException(
              'Adjusted synchronized sales require matching original batch prices.',
            );
          }
        }
        final String? singleBatchId = allocations.length == 1
            ? allocations.single['product_batch_id']?.toString()
            : null;

        await _database.customStatement(
          '''
          INSERT INTO local_sale_lines (
            local_id, sale_local_id, medicine_id, batch_id, quantity,
            unit_price, discount_amount, line_total
          ) VALUES (?, ?, ?, ?, ?, ?, ?, ?)
          ''',
          <Object?>[
            lineId,
            saleId,
            medicine.id,
            singleBatchId,
            quantity.toString(),
            unitPrice.toString(),
            discount.toString(),
            lineTotal.toString(),
          ],
        );

        subtotal += lineSubtotal;
        discountTotal += discount;
        linePayload.add(<String, Object?>{
          'local_id': lineId,
          'medicine_id': medicine.id,
          'description': medicine.brandName,
          'sale_unit': medicine.saleUnit,
          'quantity': quantity.toString(),
          'unit_price': unitPrice.toString(),
          'discount_amount': discount.toString(),
          'line_total': lineTotal.toString(),
          'batch_allocations': allocations,
        });
      }

      final originalTotal = subtotal - discountTotal;
      if (target != null) {
        if (!originalTotal.isPositive || target.compareTo(originalTotal) < 0) {
          throw const OfflinePosException(
            'The adjusted total cannot be below the original sale total.',
          );
        }
        final ordered = linePayload;
        final shares = WalkInTotalAllocator.distribute(
          ordered
              .map((line) => FixedDecimal.parse(line['line_total'].toString()))
              .toList(),
          target - originalTotal,
        );
        final auditLines = <Map<String, String>>[];
        for (var i = 0; i < ordered.length; i++) {
          final line = ordered[i];
          final original = FixedDecimal.parse(line['line_total'].toString());
          final net = original + shares[i];
          final discount = FixedDecimal.parse(
            line['discount_amount'].toString(),
          );
          final quantity = FixedDecimal.parse(line['quantity'].toString());
          final price = WalkInTotalAllocator.unitPrice(
            net + discount,
            quantity,
          );
          if (price.compareTo(FixedDecimal.parse('999999999999')) > 0) {
            throw const OfflinePosException(
              'Adjusted unit price is out of range.',
            );
          }
          await _database.customStatement(
            'UPDATE local_sale_lines SET unit_price=?,line_total=? WHERE local_id=?',
            [price.toString(), net.toString(), line['local_id']],
          );
          line['unit_price'] = price.toString();
          line['line_total'] = net.toString();
          line['original_line_total'] = original.toString();
          line['adjusted_line_total'] = net.toString();
          auditLines.add({
            'line_id': line['local_id'].toString(),
            'original': original.toString(),
            'adjusted': net.toString(),
          });
        }
        subtotal = target + discountTotal;
        await _database.customStatement(
          'INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?)',
          [
            'sale.walk_in_adjustment.v1:$saleId',
            jsonEncode({
              'actor': cashierUserId,
              'original': originalTotal.toString(),
              'adjusted': target.toString(),
              'lines': auditLines,
            }),
            now.millisecondsSinceEpoch ~/ 1000,
          ],
        );
      }
      final FixedDecimal total = subtotal - discountTotal;
      FixedDecimal tendered = FixedDecimal.zero;
      FixedDecimal cashTendered = FixedDecimal.zero;
      FixedDecimal credit = FixedDecimal.zero;
      final List<Map<String, Object?>> paymentPayload =
          <Map<String, Object?>>[];

      for (final OfflinePosPaymentInput input in request.payments) {
        if (input.reference != null && input.reference!.length > 160) {
          throw const OfflinePosException(
            'Payment references cannot exceed 160 characters.',
          );
        }
        final String paymentMethod = input.method.trim();
        if (!_offlinePaymentMethods.contains(paymentMethod)) {
          throw const OfflinePosException(
            'Offline POS currently supports cash, bank and mobile payments.',
          );
        }

        final FixedDecimal amount = FixedDecimal.parse(input.amount);
        if (!amount.isPositive) {
          throw const OfflinePosException(
            'Payment amounts must be greater than zero.',
          );
        }

        if (paymentMethod == 'credit') {
          credit += amount;
        } else {
          tendered += amount;
        }
        if (paymentMethod == 'cash') cashTendered += amount;
        final String paymentId = _idGenerator();

        await _database.customStatement(
          '''
          INSERT INTO local_sale_payments (
            local_id, sale_local_id, method, amount, reference
          ) VALUES (?, ?, ?, ?, ?)
          ''',
          <Object?>[
            paymentId,
            saleId,
            paymentMethod,
            amount.toString(),
            input.reference,
          ],
        );

        paymentPayload.add(<String, Object?>{
          'local_id': paymentId,
          'method': paymentMethod,
          'amount': amount.toString(),
          'reference': input.reference,
        });
      }

      if (credit.isPositive) {
        if (!request.allowCredit ||
            customerId == null ||
            tendered.isPositive ||
            credit != total) {
          throw const OfflinePosException(
            'Credit requires an enabled pharmacy policy, a customer and the full unpaid sale amount.',
          );
        }
        await _assertCreditAvailable(customerId, credit);
      }
      if ((tendered + credit).compareTo(total) < 0) {
        throw const OfflinePosException(
          'Payments do not cover the offline sale total.',
        );
      }

      if (target != null && tendered != target) {
        throw const OfflinePosException(
          'Adjusted invoice total must equal the cash received.',
        );
      }
      final FixedDecimal change = tendered + credit - total;
      if (change.isPositive && cashTendered.compareTo(change) < 0) {
        throw const OfflinePosException(
          'Offline overpayment can only be returned as cash change.',
        );
      }

      final int timestamp = now.millisecondsSinceEpoch ~/ 1000;

      await _database.customStatement(
        '''
        INSERT INTO local_sales (
          local_id, server_id, customer_id, stock_location_id, business_date,
          currency, status, sync_state, subtotal, discount_amount, total,
          tendered_amount, change_amount, created_at, updated_at, completed_at, prescription_reference
        ) VALUES (?, NULL, ?, ?, ?, 'AFN', 'completed', ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ''',
        <Object?>[
          saleId,
          customerId,
          stockLocationId,
          businessDate,
          standaloneAuthority == null ? 'pending' : 'standalone',
          subtotal.toString(),
          discountTotal.toString(),
          total.toString(),
          tendered.toString(),
          change.toString(),
          timestamp,
          timestamp,
          timestamp,
          prescription?.isEmpty == true ? null : prescription,
        ],
      );

      final Map<String, Object?> payload = <String, Object?>{
        'v': 1,
        if (credit.isPositive) 'mobile_credit_v1': true,
        if (target != null)
          'walk_in_adjustment_v1': {
            'original_total': originalTotal.toString(),
            'target_total': target.toString(),
          },
        'local_id': saleId,
        'idempotency_key': idempotencyKey,
        'stock_location_id': stockLocationId,
        'customer_id': customerId,
        'cashier_user_id': cashierUserId,
        if (prescription != null && prescription.isNotEmpty)
          'prescription_reference': prescription,
        'business_date': businessDate,
        'currency': 'AFN',
        'subtotal': subtotal.toString(),
        'discount_amount': discountTotal.toString(),
        'total': total.toString(),
        'tendered_amount': tendered.toString(),
        'change_amount': change.toString(),
        'lines': linePayload,
        'payments': paymentPayload,
        'created_at': now.toUtc().toIso8601String(),
      };

      if (standaloneAuthority == null) {
        await _database.customStatement(
          '''
        INSERT INTO sync_outbox_entries (
          idempotency_key, aggregate_type, aggregate_id, event_type,
          payload_json, status, attempt_count, created_at, updated_at
        ) VALUES (?, 'sale', ?, 'sale.completed', ?, 'pending', 0, ?, ?)
        ''',
          <Object?>[
            idempotencyKey,
            saleId,
            jsonEncode(payload),
            timestamp,
            timestamp,
          ],
        );
      } else {
        await _postStandalone(
          saleId: saleId,
          customer: customerId,
          location: stockLocationId,
          actor: cashierUserId,
          day: businessDate,
          now: now,
          total: total,
          credit: credit,
          change: change,
          lines: linePayload,
          payments: paymentPayload,
        );
      }

      return OfflinePosCheckoutResult(
        saleLocalId: saleId,
        subtotal: subtotal,
        discountAmount: discountTotal,
        total: total,
        tenderedAmount: tendered,
        changeAmount: change,
        idempotencyKey: idempotencyKey,
      );
    });
  }

  Future<void> _postStandalone({
    required String saleId,
    required String? customer,
    required String location,
    required String actor,
    required String day,
    required DateTime now,
    required FixedDecimal total,
    required FixedDecimal credit,
    required FixedDecimal change,
    required List<Map<String, Object?>> lines,
    required List<Map<String, Object?>> payments,
  }) async {
    final ledger = StandaloneLedger(_database);
    final stamp = now.millisecondsSinceEpoch ~/ 1000;
    final reportLines = <Map<String, String>>[];
    var cost = FixedDecimal.zero;
    for (final line in lines) {
      var lineCost = FixedDecimal.zero;
      for (final a
          in (line['batch_allocations'] as List<Map<String, Object?>>)) {
        final quantity = FixedDecimal.parse(a['quantity'].toString());
        lineCost += quantity.multiply(
          FixedDecimal.parse(a['unit_cost'].toString()),
        );
        await ledger.movement(
          batch: a['product_batch_id'].toString(),
          medicine: line['medicine_id'].toString(),
          location: location,
          type: 'sale',
          delta: FixedDecimal.zero - quantity,
          after: FixedDecimal.parse(a['balance_after'].toString()),
          source: saleId,
          now: now,
        );
      }
      cost += lineCost;
      reportLines.add({
        'medicine_id': line['medicine_id'].toString(),
        'quantity': line['quantity'].toString(),
        'cost': lineCost.toString(),
      });
    }
    final postings = <StandalonePosting>[];
    var remainingChange = change;
    for (final p in payments) {
      final method = p['method'].toString();
      var amount = FixedDecimal.parse(p['amount'].toString());
      if (method == 'cash' && remainingChange.isPositive) {
        final take = amount.compareTo(remainingChange) < 0
            ? amount
            : remainingChange;
        amount -= take;
        remainingChange -= take;
      }
      postings.add(
        StandalonePosting(
          method == 'credit'
              ? 'accounts_receivable'
              : StandaloneLedger.paymentAccount(method),
          amount,
          party: method == 'credit' ? customer : null,
        ),
      );
    }
    postings.addAll([
      StandalonePosting('sales_revenue', total, credit: true),
      StandalonePosting('cost_of_goods_sold', cost),
      StandalonePosting('inventory', cost, credit: true),
    ]);
    await ledger.post(
      id: saleId,
      type: 'sale',
      day: day,
      location: location,
      actor: actor,
      now: now,
      postings: postings,
    );
    final compact = saleId.replaceAll('-', '');
    final number =
        'OFF-${(compact.length <= 10 ? compact : compact.substring(compact.length - 10)).toUpperCase()}';
    await _database.customStatement(
      "INSERT INTO local_finance_sales(id,customer_id,number,business_date,status,currency,total,paid,due,line_count,payments_json,is_deleted,server_updated_at) VALUES (?,?,?,?,'completed','AFN',?,?,?,?,?,0,?)",
      [
        saleId,
        customer,
        number,
        day,
        total.toString(),
        (total - credit).toString(),
        credit.toString(),
        lines.length,
        jsonEncode(payments),
        stamp,
      ],
    );
    if (customer != null) {
      final debt = await _database
          .customSelect(
            "SELECT due FROM local_finance_sales WHERE customer_id=? AND status='completed' AND is_deleted=0",
            variables: [Variable<String>(customer)],
          )
          .get();
      final balance = debt.fold<FixedDecimal>(
        FixedDecimal.zero,
        (sum, r) => sum + FixedDecimal.parse(r.read<String>('due')),
      );
      await _database.customStatement(
        'UPDATE local_customers SET balance=?,server_updated_at=? WHERE id=?',
        [balance.toString(), stamp, customer],
      );
    }
    await _database.customStatement(
      "INSERT INTO local_report_sale_details(id,location_id,cashier_id,idempotency_key,tax,change_amount,lines_json,server_updated_at) VALUES (?,?,?,?,?,?,?,?)",
      [
        saleId,
        location,
        actor,
        'standalone:$saleId',
        '0.0000',
        change.toString(),
        jsonEncode(reportLines),
        stamp,
      ],
    );
  }

  Future<void> _assertCreditAvailable(
    String customerId,
    FixedDecimal amount,
  ) async {
    final coverage = await _database
        .customSelect(
          "SELECT value FROM app_metadata WHERE key='finance.complete.v1:sales'",
        )
        .getSingleOrNull();
    final customer = await _database
        .customSelect(
          'SELECT credit_limit FROM local_customer_finance WHERE id=?',
          variables: [Variable<String>(customerId)],
        )
        .getSingleOrNull();
    final limit = customer?.readNullable<String>('credit_limit');
    if (coverage?.read<String>('value') != '1' || limit == null) {
      throw const OfflinePosException(
        'Synchronize customer credit limits and sales before selling on credit.',
      );
    }
    final rows = await _database
        .customSelect(
          """
      SELECT due AS amount FROM local_finance_sales WHERE customer_id=? AND currency='AFN' AND status='completed' AND is_deleted=0
      UNION ALL
      SELECT p.amount FROM local_sale_payments p JOIN local_sales s ON s.local_id=p.sale_local_id
      WHERE s.customer_id=? AND s.currency='AFN' AND s.status='completed' AND p.method='credit'
        AND NOT EXISTS(SELECT 1 FROM local_finance_sales f WHERE f.id=s.server_id OR (s.sync_state='standalone' AND f.id=s.local_id))
        AND NOT EXISTS(SELECT 1 FROM local_report_sale_details d JOIN sync_outbox_entries o ON o.idempotency_key=d.idempotency_key
          WHERE o.aggregate_id=s.local_id AND o.event_type='sale.completed')
      """,
          variables: [
            Variable<String>(customerId),
            Variable<String>(customerId),
          ],
        )
        .get();
    final outstanding = rows.fold(
      FixedDecimal.zero,
      (sum, r) => sum + FixedDecimal.parse(r.read<String>('amount')),
    );
    if ((outstanding + amount).compareTo(FixedDecimal.parse(limit)) > 0) {
      throw const OfflinePosException(
        'Outstanding debt plus this sale exceeds the cached customer credit limit.',
      );
    }
  }

  Future<List<_OfflineBatchSnapshot>> _eligibleBatches(
    String medicineId,
    String stockLocationId,
    DateTime now,
  ) async {
    final DateTime today = DateTime(now.year, now.month, now.day);
    final int todaySeconds = today.millisecondsSinceEpoch ~/ 1000;
    final List<QueryRow> rows = await _database
        .customSelect(
          '''
      SELECT id, available_quantity, sale_price, purchase_cost
      FROM local_inventory_batches
      WHERE medicine_id = ?
        AND stock_location_id = ?
        AND status = 'active'
        AND is_deleted = 0
        AND (expires_at IS NULL OR expires_at >= ?)
      ORDER BY
        CASE WHEN expires_at IS NULL THEN 1 ELSE 0 END,
        expires_at,
        CASE WHEN server_created_at IS NULL THEN 1 ELSE 0 END,
        server_created_at,
        id
      ''',
          variables: <Variable<Object>>[
            Variable<String>(medicineId),
            Variable<String>(stockLocationId),
            Variable<int>(todaySeconds),
          ],
        )
        .get();

    return rows
        .map(
          (QueryRow row) => _OfflineBatchSnapshot(
            id: row.read<String>('id'),
            available: FixedDecimal.parse(
              row.read<String>('available_quantity'),
            ),
            storedQuantity: row.read<String>('available_quantity'),
            salePrice: FixedDecimal.parse(row.read<String>('sale_price')),
            purchaseCost: FixedDecimal.parse(row.read<String>('purchase_cost')),
          ),
        )
        .where((_OfflineBatchSnapshot batch) => batch.available.isPositive)
        .toList(growable: false);
  }

  Future<List<Map<String, Object?>>> _allocateFefo({
    required String saleLineId,
    required FixedDecimal requestedQuantity,
    required List<_OfflineBatchSnapshot> batches,
    required DateTime now,
  }) async {
    FixedDecimal remaining = requestedQuantity;
    final List<Map<String, Object?>> allocations = <Map<String, Object?>>[];
    final int timestamp = now.millisecondsSinceEpoch ~/ 1000;

    for (final _OfflineBatchSnapshot batch in batches) {
      if (!remaining.isPositive) {
        break;
      }

      final FixedDecimal take = batch.available.compareTo(remaining) < 0
          ? batch.available
          : remaining;
      final FixedDecimal availableAfter = batch.available - take;
      final String allocationId = _idGenerator();

      await _database.customStatement(
        '''
        UPDATE local_inventory_batches
        SET available_quantity = ?
        WHERE id = ? AND available_quantity = ?
        ''',
        <Object?>[availableAfter.toString(), batch.id, batch.storedQuantity],
      );
      final changed = await _database
          .customSelect('SELECT changes() AS affected')
          .getSingle();
      if (changed.read<int>('affected') != 1) {
        throw const OfflinePosException(
          'Stock changed during checkout. Refresh the catalog and retry.',
        );
      }

      await _database.customStatement(
        '''
        INSERT INTO local_sale_batch_allocations (
          local_id, sale_line_local_id, product_batch_id,
          quantity, unit_cost, created_at
        ) VALUES (?, ?, ?, ?, ?, ?)
        ''',
        <Object?>[
          allocationId,
          saleLineId,
          batch.id,
          take.toString(),
          batch.purchaseCost.toString(),
          timestamp,
        ],
      );

      allocations.add(<String, Object?>{
        'local_id': allocationId,
        'product_batch_id': batch.id,
        'quantity': take.toString(),
        'unit_cost': batch.purchaseCost.toString(),
        if (standaloneAuthority != null)
          'balance_after': availableAfter.toString(),
      });
      remaining -= take;
    }

    if (remaining.isPositive) {
      throw const OfflinePosException(
        'Insufficient locally cached eligible stock for this medicine.',
      );
    }

    return allocations;
  }

  bool _validBusinessDate(String value) {
    final match = RegExp(r'^(\d{4})-(\d{2})-(\d{2})$').firstMatch(value);
    if (match == null) return false;
    final year = int.parse(match.group(1)!);
    final month = int.parse(match.group(2)!);
    final day = int.parse(match.group(3)!);
    if (year < 1 || month < 1 || month > 12 || day < 1 || day > 31) {
      return false;
    }
    final parsed = DateTime.utc(year, month, day);
    return parsed.year == year && parsed.month == month && parsed.day == day;
  }

  String _businessDate(DateTime value) {
    final String month = value.month.toString().padLeft(2, '0');
    final String day = value.day.toString().padLeft(2, '0');
    return '${value.year}-$month-$day';
  }
}

class _OfflineBatchSnapshot {
  const _OfflineBatchSnapshot({
    required this.id,
    required this.available,
    required this.storedQuantity,
    required this.salePrice,
    required this.purchaseCost,
  });

  final String id;
  final FixedDecimal available;
  final String storedQuantity;
  final FixedDecimal salePrice;
  final FixedDecimal purchaseCost;
}
