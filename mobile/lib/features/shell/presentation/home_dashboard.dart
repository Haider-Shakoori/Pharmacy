import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/features/catalog/data/offline_catalog_browser.dart';
import 'package:businessos_pharmacy/features/reports/data/offline_sales_summary.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Compact, real-data home dashboard following the approved reference layout.
///
/// Only figures the device can compute from local data are shown. Profit and
/// receivables are intentionally omitted until those calculations exist.
class HomeDashboard extends ConsumerStatefulWidget {
  const HomeDashboard({required this.onNavigate, super.key});

  /// Called with the bottom-navigation tab index and an optional More section.
  final void Function(int tab, String? section) onNavigate;

  @override
  ConsumerState<HomeDashboard> createState() => _HomeDashboardState();
}

class _HomeDashboardState extends ConsumerState<HomeDashboard> {
  int _refreshVersion = 0;
  final TextEditingController _searchController = TextEditingController();
  String _search = '';

  @override
  void dispose() {
    _searchController.dispose();
    super.dispose();
  }

  static String _formatDate(DateTime value) =>
      '${value.year.toString().padLeft(4, '0')}-'
      '${value.month.toString().padLeft(2, '0')}-'
      '${value.day.toString().padLeft(2, '0')}';

  @override
  Widget build(BuildContext context) {
    final ModuleStrings s = ModuleStrings.of(context);
    final AppStrings appStrings = AppStrings.of(context);
    final registration = ref.watch(mobileRegistrationProvider);
    final database = registration.asData?.value == null
        ? null
        : ref.watch(pharmacyDatabaseProvider);
    final now = DateTime.now();
    final today = _formatDate(now);
    final text = Theme.of(context).textTheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: <Widget>[
        Card(
          color: AppColors.primary,
          child: Padding(
            padding: const EdgeInsets.all(18),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Row(
                  children: <Widget>[
                    const Icon(Icons.local_pharmacy_rounded,
                        color: Colors.white, size: 28),
                    const SizedBox(width: 10),
                    Expanded(
                      child: Text(
                        appStrings.dashboardWorkspace,
                        style: text.titleLarge?.copyWith(
                          color: Colors.white,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                    IconButton(
                      key: const ValueKey('dashboard-refresh'),
                      tooltip: s.refreshLocalOverview,
                      color: Colors.white,
                      onPressed: () => setState(() => _refreshVersion++),
                      icon: const Icon(Icons.refresh_rounded),
                    ),
                  ],
                ),
                const SizedBox(height: 6),
                Text(
                  appStrings.dashboardWorkspaceSubtitle,
                  style: text.bodyMedium?.copyWith(color: Colors.white70),
                ),
                const SizedBox(height: 14),
                Text(
                  appStrings.dashboardTitle,
                  style: text.headlineSmall?.copyWith(
                    color: Colors.white,
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const SizedBox(height: 4),
                Text(
                  today,
                  style: text.bodySmall?.copyWith(color: Colors.white70),
                ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        TextField(
          controller: _searchController,
          onChanged: (value) => setState(() => _search = value.trim()),
          decoration: InputDecoration(
            hintText: appStrings.dashboardSearchHint,
            prefixIcon: const Icon(Icons.search_rounded),
            suffixIcon: _search.isEmpty
                ? null
                : IconButton(
                    tooltip: MaterialLocalizations.of(context)
                        .deleteButtonTooltip,
                    onPressed: () {
                      _searchController.clear();
                      setState(() => _search = '');
                    },
                    icon: const Icon(Icons.clear_rounded),
                  ),
          ),
        ),
        const SizedBox(height: 16),
        if (database == null)
          const LinearProgressIndicator()
        else
          database.when(
            loading: () => const LinearProgressIndicator(),
            error: (Object error, StackTrace trace) =>
                Text(s.dashboardUnavailable),
            data: (db) => FutureBuilder<_DashboardData>(
              key: ValueKey('dashboard-$_refreshVersion-$today'),
              future: () async {
                final OfflineSalesSummaryRepository repository =
                    OfflineSalesSummaryRepository(db);
                final summary = await repository.forBusinessDate(today);
                final overview = await OfflineCatalogBrowser(db)
                    .inventoryOverview(now: now);
                final trend = await repository.dailyTrend(
                  _formatDate(DateTime(now.year, now.month, now.day - 6)),
                  today,
                );
                return _DashboardData(summary, overview, trend);
              }(),
              builder:
                  (
                    BuildContext context,
                    AsyncSnapshot<_DashboardData> snapshot,
                  ) {
                    if (snapshot.hasError) {
                      return Text(s.dashboardLoadError);
                    }
                    if (!snapshot.hasData) {
                      return const LinearProgressIndicator();
                    }
                    return _buildKpis(context, snapshot.data!, now);
                  },
            ),
          ),
        const SizedBox(height: 16),
        Text(
          s.quickAccess,
          style: text.titleMedium?.copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(height: 10),
        _buildQuickAccess(context),
      ],
    );
  }

  Widget _buildKpis(BuildContext context, _DashboardData data, DateTime now) {
    final ModuleStrings s = ModuleStrings.of(context);
    final AppStrings appStrings = AppStrings.of(context);
    final summary = data.summary;
    final overview = data.overview;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: <Widget>[
        Card(
          child: ListTile(
            leading: CircleAvatar(
              backgroundColor: AppColors.primaryContainer,
              foregroundColor: AppColors.primary,
              child: const Icon(Icons.medication_rounded),
            ),
            title: Text(appStrings.dashboardMedicineCount(overview.medicines)),
            subtitle: Text(appStrings.dashboardWorkspaceSubtitle),
            trailing: const Icon(Icons.chevron_right_rounded),
            onTap: () => widget.onNavigate(2, null),
          ),
        ),
        const SizedBox(height: 12),
        GridView.count(
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          crossAxisCount: 2,
          mainAxisSpacing: 10,
          crossAxisSpacing: 10,
          childAspectRatio: 1.7,
          children: <Widget>[
            _KpiTile(
              label: s.salesToday,
              value: '${summary.total.compact} AFN',
              icon: Icons.payments_outlined,
              color: AppColors.success,
              background: const Color(0xFFDAF5E6),
            ),
            _KpiTile(
              label: s.invoices,
              value: '${summary.salesCount}',
              icon: Icons.receipt_long_outlined,
              color: AppColors.primary,
              background: AppColors.primaryContainer,
            ),
            _KpiTile(
              label: s.lowStock,
              value: '${overview.outOfStock}',
              icon: Icons.inventory_2_outlined,
              color: const Color(0xFFE38A1B),
              background: const Color(0xFFFFE9D6),
            ),
            _KpiTile(
              label: s.expiringSoon,
              value: '${overview.expiringBatches}',
              icon: Icons.event_busy_outlined,
              color: const Color(0xFFD93A3A),
              background: const Color(0xFFFDE4E4),
            ),
            _KpiTile(
              label: s.expiredBatches,
              value: '${overview.expiredBatches}',
              icon: Icons.warning_amber_rounded,
              color: const Color(0xFFD93A3A),
              background: const Color(0xFFFDE4E4),
            ),
            _KpiTile(
              label: s.pendingSync,
              value: '${summary.pendingSync}',
              icon: Icons.sync_rounded,
              color: const Color(0xFF7A4FD6),
              background: const Color(0xFFE8E1FF),
            ),
          ],
        ),
        if (overview.outOfStock > 0) ...<Widget>[
          const SizedBox(height: 10),
          _DashboardAlert(
            icon: Icons.inventory_2_outlined,
            label: s.lowStock,
            value: '${overview.outOfStock}',
            color: AppColors.warning,
            background: const Color(0xFFFFE9D6),
            onTap: () => widget.onNavigate(2, null),
          ),
        ],
        if (overview.expiringBatches > 0) ...<Widget>[
          const SizedBox(height: 8),
          _DashboardAlert(
            icon: Icons.event_busy_outlined,
            label: s.expiringSoon,
            value: '${overview.expiringBatches}',
            color: AppColors.danger,
            background: const Color(0xFFFDE4E4),
            onTap: () => widget.onNavigate(2, null),
          ),
        ],
        const SizedBox(height: 12),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Text(
                  s.dailyInvoices,
                  style: const TextStyle(fontWeight: FontWeight.w700),
                ),
                const SizedBox(height: 12),
                _SalesBars(days: _lastSevenDays(data.trend, now)),
              ],
            ),
          ),
        ),
      ],
    );
  }

  /// Oldest to newest, with zero for days that had no invoices.
  List<({String label, int count})> _lastSevenDays(
    List<OfflineDailySales> trend,
    DateTime now,
  ) {
    final Map<String, int> counts = <String, int>{
      for (final OfflineDailySales day in trend)
        day.businessDate: day.salesCount,
    };
    return <({String label, int count})>[
      for (int offset = 6; offset >= 0; offset--)
        () {
          final String key = _formatDate(
            DateTime(now.year, now.month, now.day - offset),
          );
          return (label: key.substring(8), count: counts[key] ?? 0);
        }(),
    ];
  }

  Widget _buildQuickAccess(BuildContext context) {
    final ModuleStrings s = ModuleStrings.of(context);
    final List<({IconData icon, String label, int tab, String? section})>
    links = <({IconData icon, String label, int tab, String? section})>[
      (
        icon: Icons.point_of_sale_rounded,
        label: s.moduleSales,
        tab: 1,
        section: null,
      ),
      (
        icon: Icons.medication_rounded,
        label: s.moduleMedicines,
        tab: 2,
        section: null,
      ),
      (
        icon: Icons.inventory_2_rounded,
        label: s.moduleInventory,
        tab: 2,
        section: null,
      ),
      (
        icon: Icons.bar_chart_rounded,
        label: s.moduleReports,
        tab: 3,
        section: null,
      ),
      (
        icon: Icons.shopping_bag_outlined,
        label: s.modulePurchases,
        tab: 4,
        section: 'Purchases',
      ),
      (
        icon: Icons.people_alt_rounded,
        label: s.moduleCustomers,
        tab: 4,
        section: 'Customers',
      ),
      (
        icon: Icons.notifications_active_outlined,
        label: s.moduleAlerts,
        tab: 4,
        section: 'Alerts',
      ),
      (icon: Icons.sync_rounded, label: s.moduleSync, tab: 4, section: 'Sync'),
    ];

    final filtered = links.where((link) {
      if (_search.isEmpty) return true;
      return link.label.toLowerCase().contains(_search.toLowerCase());
    }).toList(growable: false);
    return GridView.count(
      shrinkWrap: true,
      physics: const NeverScrollableScrollPhysics(),
      crossAxisCount: 4,
      mainAxisSpacing: 10,
      crossAxisSpacing: 10,
      childAspectRatio: 0.9,
      children: filtered
          .map(
            (link) => Material(
              color: Colors.white,
              borderRadius: BorderRadius.circular(16),
              child: InkWell(
                borderRadius: BorderRadius.circular(16),
                onTap: () => widget.onNavigate(link.tab, link.section),
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: <Widget>[
                    Icon(link.icon, color: AppColors.primary),
                    const SizedBox(height: 6),
                    Text(
                      link.label,
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      style: const TextStyle(
                        fontSize: 12,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ],
                ),
              ),
            ),
          )
          .toList(growable: false),
    );
  }
}

class _DashboardData {
  const _DashboardData(this.summary, this.overview, this.trend);
  final OfflineSalesSummary summary;
  final InventoryOverview overview;
  final List<OfflineDailySales> trend;
}

class _SalesBars extends StatelessWidget {
  const _SalesBars({required this.days});

  final List<({String label, int count})> days;

  @override
  Widget build(BuildContext context) {
    final int peak = days.fold<int>(
      0,
      (int max, ({String label, int count}) day) =>
          day.count > max ? day.count : max,
    );
    return SizedBox(
      height: 130,
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.end,
        children: days
            .map(
              (({String label, int count}) day) => Expanded(
                child: Column(
                  mainAxisAlignment: MainAxisAlignment.end,
                  children: <Widget>[
                    Text('${day.count}', style: const TextStyle(fontSize: 11)),
                    const SizedBox(height: 4),
                    Container(
                      height: peak == 0 ? 4 : 4 + 80 * day.count / peak,
                      margin: const EdgeInsets.symmetric(horizontal: 6),
                      decoration: BoxDecoration(
                        color: day.count == 0
                            ? const Color(0xFFD5DCE8)
                            : AppColors.primary,
                        borderRadius: BorderRadius.circular(6),
                      ),
                    ),
                    const SizedBox(height: 4),
                    Text(
                      day.label,
                      style: const TextStyle(
                        fontSize: 11,
                        color: Colors.blueGrey,
                      ),
                    ),
                  ],
                ),
              ),
            )
            .toList(growable: false),
      ),
    );
  }
}

class _KpiTile extends StatelessWidget {
  const _KpiTile({
    required this.label,
    required this.value,
    required this.icon,
    required this.color,
    required this.background,
  });

  final String label;
  final String value;
  final IconData icon;
  final Color color;
  final Color background;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: background,
        borderRadius: BorderRadius.circular(16),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        mainAxisAlignment: MainAxisAlignment.center,
        children: <Widget>[
          Row(
            children: <Widget>[
              Icon(icon, size: 18, color: color),
              const SizedBox(width: 6),
              Expanded(
                child: Text(
                  label,
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: TextStyle(fontSize: 12, color: color),
                ),
              ),
            ],
          ),
          const SizedBox(height: 6),
          Text(
            value,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(
              fontSize: 18,
              fontWeight: FontWeight.w800,
              color: Color(0xFF1B2A41),
            ),
          ),
        ],
      ),
    );
  }
}

class _DashboardAlert extends StatelessWidget {
  const _DashboardAlert({
    required this.icon,
    required this.label,
    required this.value,
    required this.color,
    required this.background,
    required this.onTap,
  });

  final IconData icon;
  final String label;
  final String value;
  final Color color;
  final Color background;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    return Material(
      color: background,
      borderRadius: BorderRadius.circular(14),
      child: InkWell(
        borderRadius: BorderRadius.circular(14),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 11),
          child: Row(
            children: <Widget>[
              Icon(icon, color: color, size: 20),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  label,
                  style: TextStyle(color: color, fontWeight: FontWeight.w700),
                ),
              ),
              Text(
                value,
                style: TextStyle(color: color, fontWeight: FontWeight.w800),
              ),
              const SizedBox(width: 4),
              Icon(Icons.chevron_right_rounded, color: color),
            ],
          ),
        ),
      ),
    );
  }
}
