import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:drift/drift.dart';
import 'package:uuid/uuid.dart';

class PaymentRequestView {
  const PaymentRequestView(
    this.id,
    this.invoice,
    this.amount,
    this.currency,
    this.state,
    this.error,
  );
  final String id, invoice, amount, currency, state;
  final String? error;
}

/// A payment intent is never represented as collected/paid money locally.
/// The server posts the original invoice, ledger and daily-closing checks.
class MobilePaymentQueue {
  const MobilePaymentQueue(this.db);
  final PharmacyDatabase db;

  static bool permitted(MobileRegistration user, bool supplier) =>
      user.supportsInvoicePayments &&
      (supplier
          ? [
              'purchases.manage',
              'purchases.pay',
            ].every(user.permissions.contains)
          : ['customers.manage', 'pos.sell'].every(user.permissions.contains));

  Future<Map<String, String>> locations() async {
    final rows = await db
        .customSelect(
          'SELECT id,name FROM local_stock_locations WHERE is_active=1 AND is_deleted=0 ORDER BY name,id',
        )
        .get();
    return {
      for (final row in rows) row.read<String>('id'): row.read<String>('name'),
    };
  }

  Future<List<PaymentRequestView>> requests({
    required bool supplier,
    required String partyId,
  }) async {
    final rows = await db
        .customSelect(
          """
      SELECT r.id,COALESCE(i.number,r.invoice_id) AS invoice,r.amount,r.currency,r.state,r.error
      FROM local_mobile_payment_requests r
      LEFT JOIN ${supplier ? 'local_finance_invoices' : 'local_finance_sales'} i ON i.id=r.invoice_id
      WHERE r.kind=? AND r.party_id=? AND r.state NOT IN ('reflected','archived')
      ORDER BY r.created_at DESC,r.id
      """,
          variables: [
            Variable<String>(supplier ? 'supplier' : 'customer'),
            Variable<String>(partyId),
          ],
        )
        .get();
    return rows
        .map(
          (r) => PaymentRequestView(
            r.read<String>('id'),
            r.read<String>('invoice'),
            r.read<String>('amount'),
            r.read<String>('currency'),
            r.read<String>('state'),
            r.readNullable<String>('error'),
          ),
        )
        .toList();
  }

  Future<String> enqueue({
    required MobileRegistration user,
    required bool supplier,
    required String partyId,
    required String invoiceId,
    required FixedDecimal expectedBalance,
    required String currency,
    required String amount,
    required String method,
    String? locationId,
    String? reference,
    required Future<void> Function() authorize,
  }) async {
    if (!permitted(user, supplier)) {
      throw StateError(
        'Payment request capability or permission is unavailable.',
      );
    }
    final businessDate = user.serverBusinessDate;
    if (businessDate == null ||
        !RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(businessDate)) {
      throw StateError('Synchronize to obtain the pharmacy business day.');
    }
    final value = FixedDecimal.parse(amount);
    if (!value.isPositive ||
        value.compareTo(expectedBalance) > 0 ||
        value.compareTo(FixedDecimal.parse('999999999999')) > 0) {
      throw const FormatException(
        'Amount must be positive and within the outstanding balance.',
      );
    }
    if (!(supplier
            ? ['cash', 'bank', 'hawala', 'other']
            : ['cash', 'bank', 'mobile'])
        .contains(method)) {
      throw const FormatException('Invalid payment method.');
    }
    if (reference != null && reference.length > 160) {
      throw const FormatException('Reference is too long.');
    }
    await authorize();
    final key = const Uuid().v4();
    final kind = supplier ? 'supplier' : 'customer';
    final event = 'mobile.$kind.payment';
    final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;
    final payload = <String, Object?>{
      'idempotency_key': key,
      'invoice_id': invoiceId,
      'party_id': partyId,
      'actor_id': user.userId,
      'amount': value.toString(),
      'expected_balance': expectedBalance.toString(),
      'currency': currency,
      'method': method,
      'business_date': businessDate,
      if (supplier) 'stock_location_id': locationId,
      if (reference != null && reference.trim().isNotEmpty)
        'reference': reference.trim(),
    };
    return db.transaction(() async {
      final coverage = await db
          .customSelect(
            'SELECT value FROM app_metadata WHERE key=?',
            variables: [
              Variable<String>(
                'finance.complete.v1:${supplier ? 'purchase_invoices' : 'sales'}',
              ),
            ],
          )
          .getSingleOrNull();
      if (coverage?.read<String>('value') != '1') {
        throw StateError('Complete account synchronization first.');
      }
      final row = await db
          .customSelect(
            """
        SELECT due,currency,status FROM ${supplier ? 'local_finance_invoices' : 'local_finance_sales'}
        WHERE id=? AND ${supplier ? 'supplier_id' : 'customer_id'}=? AND is_deleted=0
        """,
            variables: [Variable<String>(invoiceId), Variable<String>(partyId)],
          )
          .getSingleOrNull();
      if (row == null ||
          row.read<String>('currency') != currency ||
          FixedDecimal.parse(row.read<String>('due')) != expectedBalance ||
          !(supplier ? ['open', 'partially_paid'] : ['completed']).contains(
            row.read<String>('status'),
          )) {
        throw StateError(
          'The cached invoice changed. Refresh and review the amount again.',
        );
      }
      final outstanding = await db
          .customSelect(
            """
        SELECT id FROM local_mobile_payment_requests WHERE kind=? AND invoice_id=? AND state NOT IN ('reflected','archived') LIMIT 1
        """,
            variables: [Variable<String>(kind), Variable<String>(invoiceId)],
          )
          .getSingleOrNull();
      if (outstanding != null) {
        throw StateError(
          'An earlier payment request must be synchronized or reconciled first.',
        );
      }
      if (supplier) {
        final active = await db
            .customSelect(
              'SELECT id FROM local_stock_locations WHERE id=? AND is_active=1 AND is_deleted=0',
              variables: [Variable<String>(locationId ?? '')],
            )
            .getSingleOrNull();
        if (active == null) {
          throw StateError('Select an active stock location.');
        }
      }
      await db.customStatement(
        """
        INSERT INTO local_mobile_payment_requests(id,kind,invoice_id,party_id,actor_id,amount,currency,expected_due,state,created_at)
        VALUES (?,?,?,?,?,?,?,?,'pending',?)
        """,
        [
          key,
          kind,
          invoiceId,
          partyId,
          user.userId,
          value.toString(),
          currency,
          (expectedBalance - value).toString(),
          now,
        ],
      );
      await db.customStatement(
        """
        INSERT INTO sync_outbox_entries(idempotency_key,aggregate_type,aggregate_id,event_type,payload_json,status,attempt_count,created_at,updated_at)
        VALUES (?,'mobile_invoice_payment',?,?,?,'pending',0,?,?)
        """,
        [key, key, event, jsonEncode(payload), now, now],
      );
      return key;
    });
  }
}
