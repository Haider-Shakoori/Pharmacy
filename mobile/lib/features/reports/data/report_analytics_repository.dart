import 'dart:convert';

import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/reports/data/offline_sales_summary.dart';
import 'package:drift/drift.dart';

String reportDate(DateTime d) =>
    '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

class ReportPeriod {
  ReportPeriod(DateTime from, DateTime to)
    : start = DateTime(from.year, from.month, from.day),
      end = DateTime(to.year, to.month, to.day) {
    if (start.isAfter(end) ||
        DateTime.utc(end.year, end.month, end.day)
                .difference(DateTime.utc(start.year, start.month, start.day))
                .inDays >
            365) {
      throw ArgumentError('Invalid report date range');
    }
  }
  final DateTime start, end;
  String get from => reportDate(start);
  String get to => reportDate(end);
  ReportPeriod get previous {
    final days =
        DateTime.utc(
          end.year,
          end.month,
          end.day,
        ).difference(DateTime.utc(start.year, start.month, start.day)).inDays +
        1;
    return ReportPeriod(
      DateTime(start.year, start.month, start.day - days),
      DateTime(start.year, start.month, start.day - 1),
    );
  }
}

class ReportMoney {
  FixedDecimal total = FixedDecimal.zero,
      netRevenue = FixedDecimal.zero,
      cost = FixedDecimal.zero;
  int count = 0, unknownCost = 0;
  FixedDecimal? get gross => unknownCost > 0 ? null : netRevenue - cost;
  double? get margin => gross == null || !netRevenue.isPositive
      ? null
      : double.parse(gross!.compact) / double.parse(netRevenue.compact) * 100;
}

class ReportSales {
  ReportSales({
    required this.complete,
    required this.asOf,
    required this.period,
  });
  final bool complete;
  final DateTime? asOf;
  final ReportPeriod period;
  final currencies = <String, ReportMoney>{};
  final byDay = <String, FixedDecimal>{};
  final dayCounts = <String, int>{};
  final byCashier = <String, FixedDecimal>{};
  final byPayment = <String, FixedDecimal>{};
  final quantities = <String, FixedDecimal>{};
  int localOnly = 0, rejected = 0, unknownProducts = 0, unknownCashChange = 0;
  List<OfflineDailySales> get trend {
    final rows = <OfflineDailySales>[];
    for (
      var day = period.start;
      !day.isAfter(period.end);
      day = DateTime(day.year, day.month, day.day + 1)
    ) {
      final date = reportDate(day);
      rows.add(
        OfflineDailySales(
          businessDate: date,
          salesCount: dayCounts[date] ?? 0,
          total: byDay[date] ?? FixedDecimal.zero,
        ),
      );
    }
    return rows;
  }
}

class ReportStock {
  FixedDecimal cost = FixedDecimal.zero,
      retail = FixedDecimal.zero,
      expired = FixedDecimal.zero,
      near30 = FixedDecimal.zero,
      near90 = FixedDecimal.zero;
  int sellableBatches = 0, expiredBatches = 0;
}

class ReportAging {
  ReportAging(this.complete, this.asOf);
  final bool complete;
  final DateTime? asOf;
  final amounts = <String, List<FixedDecimal>>{};
}

class ReportClosing {
  const ReportClosing(
    this.location,
    this.date,
    this.status,
    this.expected,
    this.counted,
    this.variance,
  );
  final String location, date, status, expected;
  final String? counted, variance;
}

class ReportAnalyticsRepository {
  const ReportAnalyticsRepository(this.db);
  final PharmacyDatabase db;
  Future<(bool, DateTime?)> coverage(String stream) async {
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

  Future<ReportSales> sales(
    ReportPeriod period, {
    bool deviceOnly = false,
  }) => db.transaction(() async {
    final state = await coverage('sales');
    final result = ReportSales(
      complete: !deviceOnly && state.$1,
      asOf: deviceOnly ? null : state.$2,
      period: period,
    );
    void add(Map<String, FixedDecimal> map, String key, FixedDecimal value) =>
        map.update(key, (v) => v + value, ifAbsent: () => value);
    void accumulate(
      String currency,
      String date,
      FixedDecimal total,
      FixedDecimal? tax,
      FixedDecimal? cost,
      String cashier,
      List<Map<String, dynamic>> payments,
      List<Map<String, dynamic>>? lines,
    ) {
      final money = result.currencies.putIfAbsent(currency, ReportMoney.new);
      money.total += total;
      money.count++;
      if (tax == null || cost == null) {
        money.unknownCost++;
      } else {
        money.netRevenue += total - tax;
        money.cost += cost;
      }
      // Breakdown in AFN only; never mix currencies or units across products.
      if (currency != 'AFN') return;
      add(result.byDay, date, total);
      result.dayCounts.update(date, (n) => n + 1, ifAbsent: () => 1);
      add(result.byCashier, cashier, total);
      for (final p in payments) {
        add(
          result.byPayment,
          p['method']?.toString() ?? 'unknown',
          FixedDecimal.parse(p['amount'].toString()),
        );
      }
      if (lines == null) {
        result.unknownProducts++;
        return;
      }
      for (final line in lines) {
        if (line['medicine_id'] == null || line['quantity'] == null) {
          result.unknownProducts++;
          continue;
        }
        add(
          result.quantities,
          line['medicine_id'].toString(),
          FixedDecimal.parse(line['quantity'].toString()),
        );
      }
    }

    if (!deviceOnly) {
      final server = await db
          .customSelect(
            """
        SELECT f.*,d.cashier_id,d.tax,d.change_amount,d.lines_json FROM local_finance_sales f
        LEFT JOIN local_report_sale_details d ON d.id=f.id AND d.server_updated_at=f.server_updated_at
        WHERE f.is_deleted=0 AND f.status='completed' AND f.business_date BETWEEN ? AND ?
        """,
            variables: [
              Variable<String>(period.from),
              Variable<String>(period.to),
            ],
          )
          .get();
      for (final row in server) {
        final raw = row.readNullable<String>('lines_json');
        final lines = raw == null
            ? null
            : (jsonDecode(raw) as List).cast<Map<String, dynamic>>();
        final FixedDecimal? cost =
            lines == null ||
                lines.isEmpty ||
                lines.any((l) => l['cost'] == null)
            ? null
            : lines.fold<FixedDecimal>(
                FixedDecimal.zero,
                (sum, l) => sum + FixedDecimal.parse(l['cost'].toString()),
              );
        final tax = row.readNullable<String>('tax');
        final changeText = row.readNullable<String>('change_amount');
        final payments = (jsonDecode(row.read<String>('payments_json')) as List)
            .cast<Map<String, dynamic>>();
        if (changeText == null && payments.any((p) => p['method'] == 'cash')) {
          result.unknownCashChange++;
          payments.removeWhere((p) => p['method'] == 'cash');
        }
        var remainingChange = changeText == null
            ? FixedDecimal.zero
            : FixedDecimal.parse(changeText);
        for (final payment in payments) {
          if (payment['method'] != 'cash' || !remainingChange.isPositive) {
            continue;
          }
          final amount = FixedDecimal.parse(payment['amount'].toString());
          final deduction = amount.compareTo(remainingChange) < 0
              ? amount
              : remainingChange;
          payment['amount'] = (amount - deduction).toString();
          remainingChange -= deduction;
        }
        accumulate(
          row.read<String>('currency'),
          row.read<String>('business_date'),
          FixedDecimal.parse(row.read<String>('total')),
          tax == null ? null : FixedDecimal.parse(tax),
          cost,
          row.readNullable<String>('cashier_id') ?? 'unknown',
          payments,
          lines,
        );
      }
    }
    final local = await db
        .customSelect(
          """
      SELECT s.*,o.payload_json FROM local_sales s
      LEFT JOIN sync_outbox_entries o ON o.aggregate_id=s.local_id AND o.event_type='sale.completed'
      WHERE s.status='completed' AND s.business_date BETWEEN ? AND ?
      ${deviceOnly ? '' : """AND NOT EXISTS(SELECT 1 FROM local_finance_sales f WHERE f.id=s.server_id OR (s.sync_state='standalone' AND f.id=s.local_id))
      AND NOT EXISTS(SELECT 1 FROM local_report_sale_details d WHERE d.idempotency_key=o.idempotency_key)"""}
      """,
          variables: [
            Variable<String>(period.from),
            Variable<String>(period.to),
          ],
        )
        .get();
    for (final row in local) {
      if (row.read<String>('sync_state') == 'rejected') {
        result.rejected++;
        continue;
      }
      if (!deviceOnly || row.read<String>('sync_state') != 'synced') {
        result.localOnly++;
      }
      final id = row.read<String>('local_id');
      final lines = await db
          .customSelect(
            """
        SELECT l.local_id,l.medicine_id,l.quantity,a.quantity AS allocated,a.unit_cost
        FROM local_sale_lines l LEFT JOIN local_sale_batch_allocations a ON a.sale_line_local_id=l.local_id
        WHERE l.sale_local_id=?
        """,
            variables: [Variable<String>(id)],
          )
          .get();
      final items = <String, Map<String, dynamic>>{};
      final allocated = <String, FixedDecimal>{};
      FixedDecimal cost = FixedDecimal.zero;
      for (final l in lines) {
        final key = l.read<String>('local_id');
        items[key] = {
          'medicine_id': l.read<String>('medicine_id'),
          'quantity': l.read<String>('quantity'),
        };
        final q = l.readNullable<String>('allocated'),
            c = l.readNullable<String>('unit_cost');
        if (q != null && c != null) {
          final qty = FixedDecimal.parse(q);
          add(allocated, key, qty);
          cost += qty.multiply(FixedDecimal.parse(c));
        }
      }
      final costKnown =
          items.isNotEmpty &&
          items.entries.every(
            (e) =>
                allocated[e.key] ==
                FixedDecimal.parse(e.value['quantity'].toString()),
          );
      final payments = await db
          .customSelect(
            'SELECT method,amount FROM local_sale_payments WHERE sale_local_id=?',
            variables: [Variable<String>(id)],
          )
          .get();
      final paymentRows = <Map<String, dynamic>>[];
      var change = FixedDecimal.parse(row.read<String>('change_amount'));
      for (final p in payments) {
        var amount = FixedDecimal.parse(p.read<String>('amount'));
        final method = p.read<String>('method');
        if (method == 'cash' && change.isPositive) {
          final subtraction = amount.compareTo(change) < 0 ? amount : change;
          amount -= subtraction;
          change -= subtraction;
        }
        paymentRows.add({'method': method, 'amount': amount.toString()});
      }
      final payload = row.readNullable<String>('payload_json');
      final cashier = payload == null
          ? 'unknown'
          : (jsonDecode(payload) as Map)['cashier_user_id']?.toString() ??
                'unknown';
      accumulate(
        row.read<String>('currency'),
        row.read<String>('business_date'),
        FixedDecimal.parse(row.read<String>('total')),
        FixedDecimal.zero,
        costKnown ? cost : null,
        cashier,
        paymentRows,
        items.isEmpty ? null : items.values.toList(),
      );
    }
    return result;
  });

  Future<ReportStock> stock(DateTime now) async {
    final result = ReportStock();
    final today = DateTime(now.year, now.month, now.day);
    final d30 = DateTime(today.year, today.month, today.day + 31),
        d90 = DateTime(today.year, today.month, today.day + 91);
    final rows = await db.customSelect("""
      SELECT b.available_quantity,b.purchase_cost,b.sale_price,b.expires_at,b.status,m.is_active
      FROM local_inventory_batches b JOIN local_medicines m ON m.id=b.medicine_id
      WHERE b.is_deleted=0 AND m.is_deleted=0
      """).get();
    for (final r in rows) {
      final q = FixedDecimal.parse(r.read<String>('available_quantity'));
      if (!q.isPositive) continue;
      final cost = q.multiply(
        FixedDecimal.parse(r.read<String>('purchase_cost')),
      );
      final stamp = r.readNullable<int>('expires_at');
      final date = stamp == null
          ? null
          : DateTime.fromMillisecondsSinceEpoch(stamp * 1000);
      if (date != null && date.isBefore(today)) {
        result.expired += cost;
        result.expiredBatches++;
        continue;
      }
      if (date != null && date.isBefore(d90)) result.near90 += cost;
      if (date != null && date.isBefore(d30)) result.near30 += cost;
      if (r.read<String>('status') != 'active' ||
          r.read<int>('is_active') != 1) {
        continue;
      }
      result.sellableBatches++;
      result.cost += cost;
      result.retail += q.multiply(
        FixedDecimal.parse(r.read<String>('sale_price')),
      );
    }
    return result;
  }

  Future<ReportAging> aging(DateTime now) => db.transaction(() async {
    final state = await coverage('sales');
    final result = ReportAging(state.$1, state.$2);
    final rows = await db
        .customSelect(
          "SELECT currency,due,business_date FROM local_finance_sales WHERE is_deleted=0 AND status='completed' AND customer_id IS NOT NULL",
        )
        .get();
    for (final r in rows) {
      final due = FixedDecimal.parse(r.read<String>('due'));
      if (!due.isPositive) continue;
      final date = DateTime.tryParse(r.read<String>('business_date'));
      final age = date == null
          ? null
          : DateTime.utc(
              now.year,
              now.month,
              now.day,
            ).difference(DateTime.utc(date.year, date.month, date.day)).inDays;
      final band = age == null || age < 0
          ? 4
          : age <= 30
          ? 0
          : age <= 60
          ? 1
          : age <= 90
          ? 2
          : 3;
      final list = result.amounts.putIfAbsent(
        r.read<String>('currency'),
        () => List.filled(5, FixedDecimal.zero),
      );
      list[band] += due;
    }
    return result;
  });

  Future<List<ReportClosing>> closings(
    ReportPeriod period, {
    int page = 0,
  }) async {
    final rows = await db
        .customSelect(
          """
      SELECT c.*,COALESCE(l.name,c.location_id) AS location FROM local_report_closings c
      LEFT JOIN local_stock_locations l ON l.id=c.location_id AND l.is_deleted=0
      WHERE c.is_deleted=0 AND c.business_date BETWEEN ? AND ?
      ORDER BY c.business_date DESC,c.id LIMIT 31 OFFSET ?
      """,
          variables: [
            Variable<String>(period.from),
            Variable<String>(period.to),
            Variable<int>(page * 30),
          ],
        )
        .get();
    return rows
        .map(
          (r) => ReportClosing(
            r.read<String>('location'),
            r.read<String>('business_date'),
            r.read<String>('status'),
            r.read<String>('expected'),
            r.readNullable<String>('counted'),
            r.readNullable<String>('variance'),
          ),
        )
        .toList();
  }
}
