import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:drift/drift.dart';

/// Totals for completed sales on this device, not tenant-wide figures.
class OfflineSalesSummary {
  const OfflineSalesSummary({
    // Nullable backing values preserve const callers and named public arguments.
    required this.salesCount,
    required this.total,
    required this.pendingSync,
    FixedDecimal? pendingTotal,
    this.rejectedCount = 0,
    FixedDecimal? rejectedTotal,
  }) :
       // ignore: prefer_initializing_formals
       _pendingTotal = pendingTotal,
       // ignore: prefer_initializing_formals
       _rejectedTotal = rejectedTotal;

  final int salesCount;
  final FixedDecimal total;
  final int pendingSync;
  final FixedDecimal? _pendingTotal;
  FixedDecimal get pendingTotal => _pendingTotal ?? FixedDecimal.zero;
  final int rejectedCount;
  final FixedDecimal? _rejectedTotal;
  FixedDecimal get rejectedTotal => _rejectedTotal ?? FixedDecimal.zero;
}

class OfflineDailySales {
  const OfflineDailySales({
    required this.businessDate,
    required this.salesCount,
    required this.total,
  });

  final String businessDate;
  final int salesCount;
  final FixedDecimal total;
}

class OfflineSalesSummaryRepository {
  const OfflineSalesSummaryRepository(
    this.database, {
    this.includeServer = false,
  });

  final PharmacyDatabase database;
  final bool includeServer;

  String get _salesSource => includeServer
      ? """
    SELECT business_date,total,'synced' AS sync_state FROM local_finance_sales
    WHERE is_deleted=0 AND status='completed' AND currency='AFN'
    UNION ALL
    SELECT s.business_date,s.total,s.sync_state FROM local_sales s
    WHERE s.status='completed' AND s.currency='AFN' AND s.sync_state<>'rejected'
      AND NOT EXISTS(SELECT 1 FROM local_finance_sales f WHERE f.id=s.server_id OR (s.sync_state='standalone' AND f.id=s.local_id))
      AND NOT EXISTS(SELECT 1 FROM local_report_sale_details d JOIN sync_outbox_entries o ON o.idempotency_key=d.idempotency_key
        WHERE o.aggregate_id=s.local_id AND o.event_type='sale.completed')
  """
      : "SELECT business_date,total,sync_state FROM local_sales WHERE status='completed' AND currency='AFN' AND sync_state<>'rejected'";

  Future<OfflineSalesSummary> forBusinessDate(String date) =>
      forBusinessDateRange(date, date);

  /// Both business dates are inclusive and must be ISO-formatted.
  Future<OfflineSalesSummary> forBusinessDateRange(
    String startDate,
    String endDate,
  ) async {
    final RegExp datePattern = RegExp(r'^\d{4}-\d{2}-\d{2}$');
    if (!datePattern.hasMatch(startDate) ||
        !datePattern.hasMatch(endDate) ||
        !_isCalendarDate(startDate) ||
        !_isCalendarDate(endDate)) {
      throw ArgumentError('Dates must use YYYY-MM-DD');
    }
    if (startDate.compareTo(endDate) > 0) {
      throw ArgumentError('Start date must not be after end date');
    }

    final List<QueryRow> rows = await database
        .customSelect(
          '''
      SELECT total, sync_state
      FROM ($_salesSource)
      WHERE business_date >= ?
        AND business_date <= ?
      ''',
          variables: <Variable<Object>>[
            Variable<String>(startDate),
            Variable<String>(endDate),
          ],
        )
        .get();

    FixedDecimal total = FixedDecimal.zero;
    int pendingSync = 0;
    FixedDecimal pendingTotal = FixedDecimal.zero;
    for (final QueryRow row in rows) {
      total += FixedDecimal.parse(row.read<String>('total'));
      if (!['synced', 'standalone'].contains(row.read<String>('sync_state'))) {
        pendingSync++;
        pendingTotal += FixedDecimal.parse(row.read<String>('total'));
      }
    }

    final rejected = await database.customSelect(
      "SELECT total FROM local_sales WHERE status='completed' AND currency='AFN' AND sync_state='rejected' AND business_date >= ? AND business_date <= ?",
      variables: [Variable<String>(startDate), Variable<String>(endDate)],
    ).get();
    final rejectedTotal = rejected.fold<FixedDecimal>(FixedDecimal.zero,
      (sum, row) => sum + FixedDecimal.parse(row.read<String>('total')));
    return OfflineSalesSummary(
      salesCount: rows.length,
      total: total,
      pendingSync: pendingSync,
      pendingTotal: pendingTotal,
      rejectedCount: rejected.length,
      rejectedTotal: rejectedTotal,
    );
  }

  static bool _isCalendarDate(String value) {
    if (value.length != 10) return false;
    final date = DateTime.tryParse(value);
    if (date == null) return false;
    final normalized =
        '${date.year.toString().padLeft(4, '0')}-'
        '${date.month.toString().padLeft(2, '0')}-'
        '${date.day.toString().padLeft(2, '0')}';
    return normalized == value;
  }

  /// One point per calendar date, including zero-sale days, for device-local trends.
  Future<List<OfflineDailySales>> dailyTrend(
    String startDate,
    String endDate,
  ) async {
    final DateTime? start = DateTime.tryParse(startDate);
    final DateTime? end = DateTime.tryParse(endDate);
    if (start == null ||
        end == null ||
        !_isCalendarDate(startDate) ||
        !_isCalendarDate(endDate) ||
        startDate.length != 10 ||
        endDate.length != 10 ||
        start.isAfter(end) ||
        end.difference(start).inDays > 365) {
      throw ArgumentError('Invalid sales trend date range');
    }
    final List<QueryRow> rows = await database
        .customSelect(
          '''
      SELECT business_date, total
      FROM ($_salesSource)
      WHERE business_date >= ? AND business_date <= ?
      ORDER BY business_date
      ''',
          variables: <Variable<Object>>[
            Variable<String>(startDate),
            Variable<String>(endDate),
          ],
        )
        .get();
    final Map<String, List<FixedDecimal>> totals =
        <String, List<FixedDecimal>>{};
    for (final QueryRow row in rows) {
      final String date = row.read<String>('business_date');
      totals
          .putIfAbsent(date, () => <FixedDecimal>[])
          .add(FixedDecimal.parse(row.read<String>('total')));
    }
    final List<OfflineDailySales> result = <OfflineDailySales>[];
    for (
      DateTime day = start;
      !day.isAfter(end);
      day = DateTime(day.year, day.month, day.day + 1)
    ) {
      final String date =
          '${day.year.toString().padLeft(4, '0')}-'
          '${day.month.toString().padLeft(2, '0')}-'
          '${day.day.toString().padLeft(2, '0')}';
      final List<FixedDecimal> values = totals[date] ?? <FixedDecimal>[];
      FixedDecimal sum = FixedDecimal.zero;
      for (final FixedDecimal value in values) {
        sum += value;
      }
      result.add(
        OfflineDailySales(
          businessDate: date,
          salesCount: values.length,
          total: sum,
        ),
      );
    }
    return result;
  }
}
