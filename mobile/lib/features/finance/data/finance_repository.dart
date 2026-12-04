import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:drift/drift.dart';

class AccountParty {
  const AccountParty({
    required this.id,
    required this.name,
    required this.phone,
    required this.email,
    required this.creditLimit,
    required this.createdAt,
  });
  final String id, name, phone, email;
  final FixedDecimal? creditLimit;
  final String? createdAt;
}

class AccountEntry {
  const AccountEntry({
    required this.id,
    required this.number,
    required this.date,
    required this.currency,
    required this.total,
    required this.due,
    required this.kind,
    this.detail = '',
  });
  final String id, number, date, currency, kind, detail;
  final FixedDecimal total, due;
}

class AccountTotals {
  AccountTotals();
  FixedDecimal due = FixedDecimal.zero;
  FixedDecimal yearly = FixedDecimal.zero;
  FixedDecimal paid = FixedDecimal.zero;
  String? oldest;
}

class AccountDetail {
  const AccountDetail({
    required this.complete,
    required this.paymentHistoryComplete,
    required this.asOf,
    required this.totals,
    required this.entries,
    required this.pendingLocal,
    required this.hasNext,
  });
  final bool complete, paymentHistoryComplete, hasNext;
  final DateTime? asOf;
  final Map<String, AccountTotals> totals;
  final List<AccountEntry> entries;
  final int pendingLocal;
}

class AccountPartyPage {
  const AccountPartyPage(this.items, this.hasNext);
  final List<AccountParty> items;
  final bool hasNext;
}

class FinanceRepository {
  const FinanceRepository(this.db);
  final PharmacyDatabase db;

  Future<AccountPartyPage> parties({
    required bool supplier,
    String search = '',
    int page = 0,
  }) async {
    if (page < 0) throw ArgumentError('Invalid page');
    final pattern =
        '%${search.trim().replaceAll('!', '!!').replaceAll('%', '!%').replaceAll('_', '!_')}%';
    final sql = supplier
        ? """
      SELECT id,name,phone,NULL AS email,NULL AS credit_limit,NULL AS created_at
      FROM local_suppliers WHERE is_deleted=0 AND (name LIKE ? ESCAPE '!' OR COALESCE(phone,'') LIKE ? ESCAPE '!' OR COALESCE(code,'') LIKE ? ESCAPE '!')
      ORDER BY name COLLATE NOCASE,id LIMIT 31 OFFSET ?
      """
        : """
      SELECT c.id,c.name,c.phone,f.email,f.credit_limit,f.created_at FROM local_customers c
      LEFT JOIN local_customer_finance f ON c.id=f.id
      WHERE c.is_deleted=0 AND (c.name LIKE ? ESCAPE '!' OR COALESCE(c.phone,'') LIKE ? ESCAPE '!' OR COALESCE(f.email,'') LIKE ? ESCAPE '!')
      ORDER BY c.name COLLATE NOCASE,c.id LIMIT 31 OFFSET ?
      """;
    final rows = await db
        .customSelect(
          sql,
          variables: [
            Variable<String>(pattern),
            Variable<String>(pattern),
            Variable<String>(pattern),
            Variable<int>(page * 30),
          ],
        )
        .get();
    return AccountPartyPage(
      rows
          .take(30)
          .map(
            (r) => AccountParty(
              id: r.read<String>('id'),
              name: r.read<String>('name'),
              phone: r.readNullable<String>('phone') ?? '',
              email: r.readNullable<String>('email') ?? '',
              creditLimit: r.readNullable<String>('credit_limit') == null
                  ? null
                  : FixedDecimal.parse(r.read<String>('credit_limit')),
              createdAt: r.readNullable<String>('created_at'),
            ),
          )
          .toList(),
      rows.length > 30,
    );
  }

  Future<(bool, DateTime?)> _coverage(String stream) async {
    final row = await db
        .customSelect(
          'SELECT value,updated_at FROM app_metadata WHERE key=?',
          variables: [Variable<String>('finance.complete.v1:$stream')],
        )
        .getSingleOrNull();
    return (
      row?.read<String>('value') == '1',
      row == null
          ? null
          : DateTime.fromMillisecondsSinceEpoch(
              row.read<int>('updated_at') * 1000,
            ),
    );
  }

  Future<AccountDetail> detail({
    required bool supplier,
    String? partyId,
    int page = 0,
    DateTime? now,
  }) => db.transaction(
    () => _detail(supplier: supplier, partyId: partyId, page: page, now: now),
  );

  Future<AccountDetail> _detail({
    required bool supplier,
    String? partyId,
    int page = 0,
    DateTime? now,
  }) async {
    if (page < 0) throw ArgumentError('Invalid page');
    final clock = now ?? DateTime.now();
    final coverage = await _coverage(supplier ? 'purchase_invoices' : 'sales');
    final paymentCoverage = await _coverage(
      supplier ? 'supplier_payments' : 'customer_settlements',
    );
    final sql = supplier
        ? """
      SELECT id,number,COALESCE(invoice_date,'') AS date,currency,total,paid,due,status,'' AS detail
      FROM local_finance_invoices WHERE is_deleted=0 AND status NOT IN ('cancelled','draft') @PARTY@
      """
        : """
      SELECT id,number,business_date AS date,currency,total,paid,due,status,CAST(line_count AS TEXT) AS detail
      FROM local_finance_sales WHERE is_deleted=0 AND status='completed' @PARTY@
      """;
    final rows = await db
        .customSelect(
          sql.replaceAll(
            '@PARTY@',
            partyId == null
                ? ''
                : 'AND ${supplier ? 'supplier_id' : 'customer_id'}=?',
          ),
          variables: [if (partyId != null) Variable<String>(partyId)],
        )
        .get();
    final totals = <String, AccountTotals>{};
    final entries = <AccountEntry>[];
    for (final row in rows) {
      final currency = row.read<String>('currency');
      final t = totals.putIfAbsent(currency, AccountTotals.new);
      final date = row.read<String>('date');
      final total = FixedDecimal.parse(row.read<String>('total'));
      final due = FixedDecimal.parse(row.read<String>('due'));
      t.due += due;
      t.paid += FixedDecimal.parse(row.read<String>('paid'));
      if (date.startsWith('${clock.year}-')) t.yearly += total;
      if (due.isPositive &&
          date.isNotEmpty &&
          (t.oldest == null || date.compareTo(t.oldest!) < 0)) {
        t.oldest = date;
      }
      entries.add(
        AccountEntry(
          id: row.read<String>('id'),
          number: row.read<String>('number'),
          date: date,
          currency: currency,
          total: total,
          due: due,
          kind: supplier ? 'invoice' : 'sale',
          detail: row.read<String>('detail'),
        ),
      );
    }
    if (supplier) {
      final payments = await db
          .customSelect(
            """
        SELECT id,number,paid_at,currency,amount,method FROM local_finance_supplier_payments
        WHERE is_deleted=0 ${partyId == null ? '' : 'AND supplier_id=?'}
        """,
            variables: [if (partyId != null) Variable<String>(partyId)],
          )
          .get();
      for (final row in payments) {
        entries.add(
          AccountEntry(
            id: row.read<String>('id'),
            number: row.read<String>('number'),
            date: row.read<String>('paid_at'),
            currency: row.read<String>('currency'),
            total: FixedDecimal.parse(row.read<String>('amount')),
            due: FixedDecimal.zero,
            kind: 'payment',
            detail: row.read<String>('method'),
          ),
        );
      }
    }
    if (!supplier) {
      final payments = await db
          .customSelect(
            """
        SELECT id,paid_at,currency,amount,method FROM local_finance_customer_payments
        WHERE is_deleted=0 ${partyId == null ? '' : 'AND customer_id=?'}
        """,
            variables: [if (partyId != null) Variable<String>(partyId)],
          )
          .get();
      for (final row in payments) {
        entries.add(
          AccountEntry(
            id: row.read<String>('id'),
            number: row.read<String>('id'),
            date: row.read<String>('paid_at'),
            currency: row.read<String>('currency'),
            total: FixedDecimal.parse(row.read<String>('amount')),
            due: FixedDecimal.zero,
            kind: 'payment',
            detail: row.read<String>('method'),
          ),
        );
      }
    }
    // Pending local POS sales are not added to server debt or annual totals.
    final pending = supplier
        ? 0
        : (await db
                  .customSelect(
                    """
      SELECT COUNT(*) AS n FROM local_sales WHERE status='completed'
      AND (server_id IS NULL OR NOT EXISTS(SELECT 1 FROM local_finance_sales f WHERE f.id=local_sales.server_id))
      ${partyId == null ? '' : 'AND customer_id=?'}
      """,
                    variables: [if (partyId != null) Variable<String>(partyId)],
                  )
                  .getSingle())
              .read<int>('n');
    entries.sort((a, b) {
      final cmp = b.date.compareTo(a.date);
      return cmp == 0 ? b.id.compareTo(a.id) : cmp;
    });
    return AccountDetail(
      complete: coverage.$1,
      paymentHistoryComplete: paymentCoverage.$1,
      asOf: coverage.$2,
      totals: totals,
      entries: entries.skip(page * 30).take(30).toList(),
      pendingLocal: pending,
      hasNext: entries.length > (page + 1) * 30,
    );
  }
}

/// Only the registered tenant's HTTPS Darmaltoon origin is used. Never send
/// access tokens or credentials into the browser or WhatsApp.
Uri? financeWebUrl(String? cloudBase, List<String> segments) {
  final base = Uri.tryParse(cloudBase ?? '');
  if (base == null ||
      base.scheme != 'https' ||
      !base.host.endsWith('.darmaltoon.com') ||
      base.userInfo.isNotEmpty ||
      base.hasQuery ||
      base.hasFragment ||
      (base.path.isNotEmpty && base.path != '/') ||
      base.port != 443 ||
      segments.any(
        (s) =>
            s.isEmpty ||
            s == '.' ||
            s == '..' ||
            s.contains('/') ||
            s.contains('\\'),
      )) {
    return null;
  }
  return base.replace(pathSegments: segments);
}

String? reminderPhone(String input) {
  final normalized = input.trim().replaceAll(RegExp(r'[\s()-]'), '');
  if (RegExp(r'^07\d{8}$').hasMatch(normalized)) {
    return '93${normalized.substring(1)}';
  }
  if (RegExp(r'^\+?[1-9]\d{7,14}$').hasMatch(normalized) &&
      (normalized.startsWith('+') || normalized.startsWith('93'))) {
    return normalized.replaceFirst('+', '');
  }
  return null;
}

/// Existing tenant web forms: customer detail and supplier edit contain the
/// bulk-payment form. The statement route is print/filter only.
List<String> financePaymentPath(bool supplier, String id) =>
    supplier ? ['suppliers', id, 'edit'] : ['customers', id];
