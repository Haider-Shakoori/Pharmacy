import 'dart:convert';

import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

/// Explicit client allowlist for the staged backend command contracts.
/// Never convert legacy event types or infer missing stock locations.
enum MobileBranchCommandType {
  createPurchase('mobile.branch.purchase.create'),
  transitionPurchase('mobile.branch.purchase.transition'),
  captureReceipt('mobile.branch.receipt.capture'),
  postReceipt('mobile.branch.receipt.post'),
  postInvoice('mobile.branch.invoice.post'),
  adjustInventory('mobile.branch.inventory.adjust'),
  returnSale('mobile.branch.sale.return'),
  checkout('mobile.branch.sale.checkout'),
  customerPayment('mobile.customer.payment'),
  supplierPayment('mobile.supplier.payment'),
  supplierCredit('mobile.supplier.credit_note'),
  expiredWriteOff('mobile.inventory.write_off');

  const MobileBranchCommandType(this.event);
  final String event;

  static MobileBranchCommandType parse(String value) => values.firstWhere(
    (type) => type.event == value,
    orElse: () => throw const FormatException('Unsupported branch command.'),
  );

  Set<String> requiredPermissions(Map<String, dynamic> payload) =>
      switch (this) {
        MobileBranchCommandType.createPurchase ||
        MobileBranchCommandType.captureReceipt ||
        MobileBranchCommandType.postInvoice => {'purchases.manage'},
        MobileBranchCommandType.transitionPurchase =>
          payload['operation'] == 'approve'
              ? {'purchases.approve'}
              : {'purchases.manage'},
        MobileBranchCommandType.postReceipt => {'inventory.manage'},
        MobileBranchCommandType.adjustInventory ||
        MobileBranchCommandType.expiredWriteOff => {'inventory.adjust'},
        MobileBranchCommandType.returnSale => {'returns.manage'},
        MobileBranchCommandType.checkout => {'pos.sell'},
        MobileBranchCommandType.customerPayment => {
          'customers.manage',
          'pos.sell',
        },
        MobileBranchCommandType.supplierPayment => {
          'purchases.manage',
          'purchases.pay',
        },
        MobileBranchCommandType.supplierCredit => {
          'inventory.adjust',
          'purchases.manage',
          'accounting.manage',
        },
      };

  String get locationField =>
      this == supplierCredit ? 'location_id' : 'stock_location_id';
}

class MobileBranchCommand {
  MobileBranchCommand._(
    this.type,
    this.branch,
    this.location,
    this.key,
    this.payload,
  );

  factory MobileBranchCommand.create({
    required MobileBranchCommandType type,
    required MobileBranchScope scope,
    required String branch,
    required String location,
    required String key,
    required Map<String, Object?> details,
  }) {
    if (details.keys.any(
      {
        'actor_id',
        'idempotency_key',
        'stock_location_id',
        'location_id',
      }.contains,
    )) {
      throw const FormatException(
        'Command identity must be assigned by current authority.',
      );
    }
    // Make an immutable serialized snapshot before issuing the event. In
    // particular, never let a mutable form or retry change a command payload.
    final snapshot = jsonDecode(jsonEncode(details)) as Map<String, dynamic>;
    return MobileBranchCommand.fromRecord({
      'type': type.event,
      'branch': branch,
      'location': location,
      'key': key,
      'payload': {
        ...snapshot,
        'actor_id': scope.userId,
        'idempotency_key': key,
        type.locationField: location,
      },
    }, scope);
  }

  factory MobileBranchCommand.fromRecord(
    Map<String, dynamic> record,
    MobileBranchScope scope,
  ) {
    final type = MobileBranchCommandType.parse(record['type'] as String);
    final branch = record['branch'] as String;
    final location = record['location'] as String;
    final key = record['key'] as String;
    final payload =
        jsonDecode(jsonEncode(record['payload'])) as Map<String, dynamic>;
    if (!RegExp(
          r'^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
        ).hasMatch(key) ||
        !scope.locationsFor(branch).contains(location) ||
        payload[type.locationField] != location ||
        payload.containsKey(
          type.locationField == 'location_id'
              ? 'stock_location_id'
              : 'location_id',
        ) ||
        payload['actor_id'] != scope.userId ||
        payload['idempotency_key'] != key ||
        !scope.permissions.containsAll(type.requiredPermissions(payload))) {
      throw const MobileSyncException(
        'Branch command identity or permission denied.',
      );
    }
    _validate(type, payload);
    final encoded = jsonEncode(payload);
    if (utf8.encode(encoded).length > 32768) {
      throw const FormatException('Branch command exceeds size limit.');
    }
    return MobileBranchCommand._(type, branch, location, key, encoded);
  }

  final MobileBranchCommandType type;
  final String branch, location, key;
  final String payload;

  Map<String, dynamic> get details =>
      jsonDecode(payload) as Map<String, dynamic>;
  Map<String, dynamic> toRecord() => {
    'type': type.event,
    'branch': branch,
    'location': location,
    'key': key,
    'payload': details,
  };
  SyncOutboxEvent toEvent() => SyncOutboxEvent(
    idempotencyKey: key,
    aggregateId: key,
    eventType: type.event,
    payload: details,
  );

  static void _validate(MobileBranchCommandType type, Map<String, dynamic> p) {
    Never invalid() =>
        throw const FormatException('Incomplete or invalid branch command.');
    void id(String key, [Map<String, dynamic>? row]) {
      final value = (row ?? p)[key];
      if (value is! String ||
          !RegExp(
            r'^[0-9A-HJKMNP-TV-Z]{26}$',
            caseSensitive: false,
          ).hasMatch(value)) {
        invalid();
      }
    }

    FixedDecimal decimal(
      String key, {
      Map<String, dynamic>? row,
      bool zero = false,
      bool negative = false,
    }) {
      final value = (row ?? p)[key];
      if (value is! String ||
          !RegExp(r'^-?\d{1,12}(?:\.\d{1,4})?$').hasMatch(value)) {
        invalid();
      }
      final amount = FixedDecimal.parse(value);
      if ((!zero && amount.isZero) || (!negative && amount.isNegative)) {
        invalid();
      }
      return amount;
    }

    void date(String key) {
      final value = p[key];
      if (value is! String || !RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(value)) {
        invalid();
      }
      final parsed = DateTime.tryParse(value);
      if (parsed == null ||
          parsed.toIso8601String().substring(0, 10) != value) {
        invalid();
      }
    }

    void reason() {
      final value = p['reason'];
      if (value is! String || value.trim().isEmpty || value.length > 500) {
        invalid();
      }
    }

    void lines(String key, void Function(Map<String, dynamic>) validate) {
      final list = p['lines'];
      if (list is! List || list.isEmpty || list.length > 100) invalid();
      final seen = <String>{};
      for (final row in list) {
        if (row is! Map<String, dynamic>) invalid();
        id(key, row);
        if (!seen.add(row[key] as String)) invalid();
        validate(row);
      }
    }

    FixedDecimal settlements(String key, Set<String> methods) {
      final list = p[key];
      if (list is! List || list.isEmpty || list.length > 4) invalid();
      final used = <String>{};
      var total = FixedDecimal.zero;
      for (final row in list) {
        if (row is! Map<String, dynamic> ||
            row['method'] is! String ||
            !methods.contains(row['method']) ||
            !used.add(row['method'] as String)) {
          invalid();
        }
        total += decimal('amount', row: row);
      }
      return total;
    }

    switch (type) {
      case MobileBranchCommandType.createPurchase:
        id('supplier_id');
        date('order_date');
        if (p['currency'] != 'AFN') invalid();
        lines('medicine_id', (row) {
          decimal('ordered_quantity', row: row);
          decimal('unit_cost', row: row, zero: true);
        });
      case MobileBranchCommandType.transitionPurchase:
        id('purchase_order_id');
        if (!{'submit', 'approve', 'cancel'}.contains(p['operation'])) {
          invalid();
        }
      case MobileBranchCommandType.captureReceipt:
        id('purchase_order_id');
        date('received_at');
        lines('purchase_order_line_id', (row) {
          decimal('received_quantity', row: row);
          decimal('unit_cost', row: row, zero: true);
        });
      case MobileBranchCommandType.postReceipt:
        id('goods_receipt_id');
      case MobileBranchCommandType.postInvoice:
        id('purchase_order_id');
        id('goods_receipt_id');
        date('invoice_date');
        decimal('expected_total');
        final number = p['supplier_invoice_number'];
        if (number is! String || number.trim().isEmpty || number.length > 120) {
          invalid();
        }
      case MobileBranchCommandType.adjustInventory:
        id('batch_id');
        date('business_date');
        reason();
        final qty = decimal('expected_quantity', zero: true);
        final delta = decimal('quantity_delta', negative: true);
        if ((qty + delta).isNegative ||
            !{
              'count_correction',
              'damage',
              'wastage',
              'found_stock',
              'other',
            }.contains(p['reason_code'])) {
          invalid();
        }
      case MobileBranchCommandType.returnSale:
        id('sale_id');
        date('business_date');
        reason();
        lines('sale_line_id', (row) {
          decimal('quantity', row: row);
        });
        if (p.containsKey('expected_due')) decimal('expected_due', zero: true);
        settlements('refunds', {'cash', 'bank', 'mobile', 'credit'});
      case MobileBranchCommandType.checkout:
        date('business_date');
        if (p['customer_id'] != null) id('customer_id');
        lines('medicine_id', (row) {
          decimal('quantity', row: row);
        });
        if (settlements('payments', {'cash', 'bank', 'mobile', 'credit'}) !=
            decimal('expected_total')) {
          invalid();
        }
        final payments = p['payments'] as List;
        if (payments.any((row) => row is Map && row['method'] == 'credit') &&
            p['customer_id'] == null) {
          invalid();
        }
      case MobileBranchCommandType.customerPayment:
      case MobileBranchCommandType.supplierPayment:
        id('invoice_id');
        id('party_id');
        date('business_date');
        final amount = decimal('amount'), balance = decimal('expected_balance');
        final methods = type == MobileBranchCommandType.customerPayment
            ? {'cash', 'bank', 'mobile'}
            : {'cash', 'bank', 'hawala', 'other'};
        if (amount.compareTo(balance) > 0 ||
            p['currency'] != 'AFN' ||
            !methods.contains(p['method'])) {
          invalid();
        }
      case MobileBranchCommandType.supplierCredit:
        id('invoice_id');
        id('supplier_id');
        id('batch_id');
        date('business_date');
        reason();
        if (decimal('quantity').compareTo(decimal('expected_quantity')) > 0 ||
            decimal('expected_credit').compareTo(decimal('expected_due')) > 0) {
          invalid();
        }
      case MobileBranchCommandType.expiredWriteOff:
        id('batch_id');
        decimal('quantity');
        reason();
    }
  }
}
