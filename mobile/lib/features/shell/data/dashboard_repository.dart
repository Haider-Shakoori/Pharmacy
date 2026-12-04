import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/alerts/data/operational_alert_repository.dart';
import 'package:businessos_pharmacy/features/alerts/domain/operational_alert.dart';
import 'package:businessos_pharmacy/features/reports/data/offline_sales_summary.dart';
import 'package:businessos_pharmacy/features/reports/data/report_analytics_repository.dart';

String dashboardDate(DateTime date) =>
    '${date.year.toString().padLeft(4, '0')}-'
    '${date.month.toString().padLeft(2, '0')}-'
    '${date.day.toString().padLeft(2, '0')}';

DateTime dashboardWeekStart(DateTime date) =>
    DateTime(date.year, date.month, date.day - ((date.weekday + 1) % 7));

class DashboardSnapshot {
  const DashboardSnapshot({
    required this.today,
    required this.previousWeekDay,
    required this.week,
    required this.alerts,
    required this.sync,
    this.owed,
    this.serverSales = false,
  });

  final OfflineSalesSummary? today;
  final OfflineSalesSummary? previousWeekDay;
  final List<OfflineDailySales> week;
  final OperationalAlertSnapshot? alerts;
  final SyncStatusSnapshot sync;
  final FixedDecimal? owed;
  final bool serverSales;

  FixedDecimal get weeklyTotal =>
      week.fold(FixedDecimal.zero, (total, day) => total + day.total);

  double? get comparisonPercent {
    final before = previousWeekDay?.total;
    final current = today?.total;
    if (before == null || current == null || !before.isPositive) return null;
    final result =
        (double.parse(current.compact) / double.parse(before.compact) - 1) *
        100;
    return result.isFinite ? result : null;
  }
}

/// Read-only tenant-local dashboard. No web request or transaction on render.
class DashboardRepository {
  const DashboardRepository(this.database);
  final PharmacyDatabase database;

  Future<DashboardSnapshot> load(MobileRegistration user, DateTime now) async {
    final permissions = user.permissions;
    final canSeeSales =
        permissions.contains('pos.sell') ||
        permissions.contains('reports.view');
    final canSeeStock =
        permissions.contains('pos.sell') ||
        permissions.contains('inventory.manage');
    final analytics = ReportAnalyticsRepository(database);
    final serverSales =
        permissions.contains('reports.view') &&
        (await analytics.coverage('sales')).$1;
    final sales = OfflineSalesSummaryRepository(
      database,
      includeServer: serverSales,
    );
    final canSeeDebt =
        permissions.contains('customers.manage') ||
        permissions.contains('reports.view');
    final aging = canSeeDebt ? await analytics.aging(now) : null;
    final owed = aging != null && aging.complete
        ? (aging.amounts['AFN'] ?? <FixedDecimal>[]).fold(
            FixedDecimal.zero,
            (a, b) => a + b,
          )
        : null;
    final date = dashboardDate(now);
    return DashboardSnapshot(
      owed: owed,
      serverSales: serverSales,
      today: canSeeSales ? await sales.forBusinessDate(date) : null,
      previousWeekDay: canSeeSales
          ? await sales.forBusinessDate(
              dashboardDate(DateTime(now.year, now.month, now.day - 7)),
            )
          : null,
      week: canSeeSales
          ? await sales.dailyTrend(dashboardDate(dashboardWeekStart(now)), date)
          : const [],
      alerts: canSeeStock
          ? await OperationalAlertRepository(
              database,
              lowStockThreshold: user.lowStockThreshold,
              nearExpiryDays: user.nearExpiryDays,
              clock: () => now,
            ).snapshot()
          : null,
      sync: await MobileSyncRepository(database).status(),
    );
  }
}
