import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/alerts/domain/operational_alert.dart';
import 'package:businessos_pharmacy/features/shell/data/dashboard_repository.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

String _local(BuildContext context, String en, String fa, String ps) =>
    switch (Localizations.localeOf(context).languageCode) {
      'fa' => fa,
      'ps' => ps,
      _ => en,
    };

class HomeDashboard extends ConsumerStatefulWidget {
  const HomeDashboard({required this.onNavigate, super.key});
  final void Function(int tab, String? section) onNavigate;

  @override
  ConsumerState<HomeDashboard> createState() => _HomeDashboardState();
}

class _HomeDashboardState extends ConsumerState<HomeDashboard> {
  Stream<DashboardSnapshot>? _stream;
  PharmacyDatabase? _db;
  MobileRegistration? _user;
  String? _date;
  int? _selectedDay;

  void _refresh() => setState(() {
    _stream = null;
    _selectedDay = null;
  });

  Stream<DashboardSnapshot> _load(
    PharmacyDatabase db,
    MobileRegistration user,
    DateTime now,
  ) {
    if (_stream == null ||
        !identical(_db, db) ||
        _user?.tenantId != user.tenantId ||
        _user?.userId != user.userId ||
        _user?.permissions.join(",") != user.permissions.join(",") ||
        _user?.lowStockThreshold != user.lowStockThreshold ||
        _user?.nearExpiryDays != user.nearExpiryDays ||
        _user?.accessExpiresAt != user.accessExpiresAt ||
        _date != dashboardDate(now)) {
      _db = db;
      _user = user;
      _date = dashboardDate(now);
      _stream = _watchDashboard(db, user);
    }
    return _stream!;
  }

  // Raw SQL and background-isolate writes do not always emit Drift table
  // notifications. Re-read the local snapshot while the dashboard is mounted.
  Stream<DashboardSnapshot> _watchDashboard(
    PharmacyDatabase db, MobileRegistration user,
  ) async* {
    while (true) {
      yield await DashboardRepository(db).load(user, DateTime.now());
      await Future<void>.delayed(const Duration(seconds: 5));
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    final registration = ref.watch(mobileRegistrationProvider);
    final user = registration.value;
    final now = DateTime.now();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    user?.tenantName ?? 'Darmaltoon',
                    style: Theme.of(context).textTheme.bodyMedium,
                  ),
                  Text(
                    user == null
                        ? s.dashboard
                        : '${_local(context, 'Salaam,', 'سلام،', 'سلام،')} ${user.userName}',
                    style: Theme.of(context).textTheme.headlineSmall?.copyWith(
                      fontWeight: FontWeight.w800,
                      color: AppColors.navy,
                    ),
                  ),
                ],
              ),
            ),
            IconButton(
              key: const ValueKey('dashboard-refresh'),
              tooltip: s.refreshLocalOverview,
              onPressed: _refresh,
              icon: const Icon(Icons.refresh_rounded),
            ),
          ],
        ),
        const SizedBox(height: 12),
        if (user == null) ...[
          if (registration.isLoading)
            const LinearProgressIndicator()
          else
            Text(
              registration.hasError
                  ? s.dashboardUnavailable
                  : AppStrings.of(context).registrationRequired,
            ),
          const SizedBox(height: 12),
        ] else
          ref
              .watch(pharmacyDatabaseProvider)
              .when(
                loading: () => Column(
                  children: [
                    const LinearProgressIndicator(),
                    _quickSection(context, user),
                  ],
                ),
                error: (error, trace) => Column(
                  children: [
                    Text(s.dashboardUnavailable),
                    _quickSection(context, user),
                  ],
                ),
                data: (db) => StreamBuilder<DashboardSnapshot>(
                  stream: _load(db, user, now),
                  builder: (context, snapshot) {
                    if (!snapshot.hasError && snapshot.connectionState != ConnectionState.done &&
                        !snapshot.hasData) {
                      return Column(
                        children: [
                          const LinearProgressIndicator(),
                          _quickSection(context, user),
                        ],
                      );
                    }
                    if (snapshot.hasError || !snapshot.hasData) {
                      return Column(
                        children: [
                          Text(s.dashboardLoadError),
                          _quickSection(context, user),
                        ],
                      );
                    }
                    return _metrics(context, user, snapshot.data!, now);
                  },
                ),
              ),
        if (user == null) _quickSection(context, user),
        const SizedBox(height: 12),
        OutlinedButton.icon(
          onPressed: () => widget.onNavigate(3, null),
          icon: const Icon(Icons.bar_chart),
          label: Text(s.moduleReports),
        ),
      ],
    );
  }

  Widget _metrics(
    BuildContext context,
    MobileRegistration user,
    DashboardSnapshot data,
    DateTime now,
  ) {
    final s = ModuleStrings.of(context);
    final a = AppStrings.of(context);
    final today = data.today;
    final alerts = data.alerts;
    final last = data.sync.lastSyncedAt;
    final compare = data.comparisonPercent;
    final expiryWindow = user.nearExpiryDays;
    final unavailable = _local(
      context,
      'Not available',
      'در دسترس نیست',
      'شتون نه لري',
    );
    final material = MaterialLocalizations.of(context);
    final time = last == null
        ? a.syncNever
        : '${a.syncLast}: ${material.formatShortDate(last)} ${material.formatTimeOfDay(TimeOfDay.fromDateTime(last))}';
    final items = <Widget>[
      _Metric(
        label: s.lowStock,
        value: alerts == null ? '—' : '${alerts.lowStockCount}',
        detail: _local(
          context,
          'Threshold: ${user.lowStockThreshold}',
          'حد: ${user.lowStockThreshold}',
          'حد: ${user.lowStockThreshold}',
        ),
        onTap: alerts == null ? null : () => widget.onNavigate(4, 'Alerts'),
      ),
      _Metric(
        label: _local(context, 'Owed to you', 'طلب شما', 'ستاسو طلب'),
        value: data.owed == null ? '—' : 'AFN ${data.owed!.compact}',
        detail: data.owed == null
            ? _local(
                context,
                'Needs balance sync',
                'نیاز به همگام‌سازی حساب',
                'د حساب همغږي اړینه ده',
              )
            : _local(
                context,
                'Cached customer debt',
                'قرض محلی مشتریان',
                'ځايي د پېرېدونکو پور',
              ),
        onTap:
            user.permissions.contains('customers.manage') ||
                user.permissions.contains('pos.sell')
            ? () => widget.onNavigate(4, 'Customers')
            : null,
      ),
      _Metric(
        label: s.expiringSoon,
        value: alerts == null ? '—' : '${alerts.nearExpiryCount}',
        detail: _local(
          context,
          'Next $expiryWindow days',
          '$expiryWindow روز آینده',
          'راتلونکې $expiryWindow ورځې',
        ),
        onTap: alerts == null ? null : () => widget.onNavigate(4, 'Alerts'),
      ),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Container(
          padding: const EdgeInsets.all(16),
          decoration: BoxDecoration(
            color: AppColors.primary,
            borderRadius: BorderRadius.circular(20),
          ),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(s.salesToday, style: const TextStyle(color: Colors.white)),
              const SizedBox(height: 8),
              Text(
                today == null ? unavailable : 'AFN ${today.total.compact}',
                style: const TextStyle(
                  color: Colors.white,
                  fontSize: 30,
                  fontWeight: FontWeight.w800,
                ),
              ),
              if (today != null)
                Text(
                  '${today.salesCount} ${s.invoices}',
                  style: const TextStyle(color: Colors.white),
                ),
              if (today != null) ...[
                Text(
                  _local(context,
                    'Confirmed: AFN ${(today.total - today.pendingTotal).compact}',
                    'تأیید شده: AFN ${(today.total - today.pendingTotal).compact}',
                    'تایید شوی: AFN ${(today.total - today.pendingTotal).compact}'),
                  style: const TextStyle(color: Colors.white),
                ),
                Text(
                  _local(context,
                    'Pending: ${today.pendingSync} · AFN ${today.pendingTotal.compact}',
                    'در انتظار: ${today.pendingSync} · AFN ${today.pendingTotal.compact}',
                    'په تمه: ${today.pendingSync} · AFN ${today.pendingTotal.compact}'),
                  style: const TextStyle(color: Colors.white),
                ),
                if (today.rejectedCount > 0)
                  Text(
                    _local(context,
                      'Rejected (excluded): ${today.rejectedCount} · AFN ${today.rejectedTotal.compact}',
                      'رد شده (خارج از مجموع): ${today.rejectedCount} · AFN ${today.rejectedTotal.compact}',
                      'رد شوی (په مجموعه کې نشته): ${today.rejectedCount} · AFN ${today.rejectedTotal.compact}'),
                    style: const TextStyle(color: Colors.white),
                  ),
              ],
              if (compare != null)
                Text(
                  _local(
                    context,
                    '${compare >= 0 ? '+' : ''}${compare.toStringAsFixed(1)}% vs same weekday last week (full day)',
                    '${compare.toStringAsFixed(1)}٪ نسبت به روز مشابه هفته قبل (روز کامل)',
                    '${compare.toStringAsFixed(1)}٪ د تېرې اوونۍ هماغه ورځې په پرتله (بشپړه ورځ)',
                  ),
                  style: const TextStyle(color: Colors.white),
                ),
              const SizedBox(height: 8),
              Text(
                _local(
                  context,
                  data.serverSales
                      ? 'Synced and device sales (AFN)'
                      : 'Device sales only',
                  data.serverSales
                      ? 'فروش همگام‌شده و دستگاه (AFN)'
                      : 'فروش همین دستگاه',
                  data.serverSales
                      ? 'همغږي شوی او ځايي پلور (AFN)'
                      : 'یوازې د دې وسیلې پلور',
                ),
                style: const TextStyle(color: Colors.white),
              ),
              TextButton.icon(
                style: TextButton.styleFrom(
                  foregroundColor: Colors.white,
                  padding: EdgeInsets.zero,
                ),
                onPressed: () => widget.onNavigate(4, 'Sync'),
                icon: const Icon(Icons.sync, size: 18),
                label: Text(
                  '$time · ${a.syncPending}: ${data.sync.pending} · ${a.syncRejected}: ${data.sync.rejected}',
                ),
              ),
            ],
          ),
        ),
        const SizedBox(height: 12),
        LayoutBuilder(
          builder: (context, constraints) {
            final columns = MediaQuery.textScalerOf(context).scale(14) > 20
                ? 1
                : 3;
            return Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final item in items)
                  SizedBox(
                    width: (constraints.maxWidth - 8 * (columns - 1)) / columns,
                    child: item,
                  ),
              ],
            );
          },
        ),
        const SizedBox(height: 12),
        if (today != null) DarmaltoonCard(child: _chart(context, data, now)),
        _quickSection(context, user),
        const SizedBox(height: 12),
        if (alerts != null)
          DarmaltoonCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  _local(
                    context,
                    'Needs attention',
                    'نیاز به توجه',
                    'پاملرنې ته اړتیا',
                  ),
                  style: Theme.of(context).textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.w800),
                ),
                if (alerts.alerts.isEmpty) Text(a.alertsNone),
                for (final alert in alerts.alerts.take(4))
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    leading: Icon(
                      alert.severity == OperationalAlertSeverity.critical
                          ? Icons.error_outline
                          : Icons.warning_amber_rounded,
                      color: alert.severity == OperationalAlertSeverity.critical
                          ? AppColors.danger
                          : AppColors.warning,
                    ),
                    title: Text(alert.title),
                    subtitle: Text(alert.detail),
                    trailing: const Icon(Icons.chevron_right),
                    onTap: () => widget.onNavigate(4, 'Alerts'),
                  ),
                TextButton(
                  onPressed: () => widget.onNavigate(4, 'Alerts'),
                  child: Text(s.moduleAlerts),
                ),
              ],
            ),
          ),
      ],
    );
  }

  Widget _chart(BuildContext context, DashboardSnapshot data, DateTime now) {
    final material = MaterialLocalizations.of(context);
    final start = dashboardWeekStart(now);
    final amounts = List<double>.generate(
      7,
      (i) =>
          i < data.week.length ? double.parse(data.week[i].total.compact) : 0,
    );
    final peak = amounts.fold<double>(
      0,
      (max, amount) => amount.isFinite && amount > max ? amount : max,
    );
    final selected = _selectedDay;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          _local(
            context,
            'Sales this week',
            'فروش این هفته',
            'د دې اوونۍ پلور',
          ),
          style: Theme.of(context).textTheme.titleMedium
              ?.copyWith(fontWeight: FontWeight.w800),
        ),
        Text('AFN ${data.weeklyTotal.compact}'),
        const SizedBox(height: 12),
        Row(
          crossAxisAlignment: CrossAxisAlignment.end,
          children: [
            for (var i = 0; i < 7; i++)
              Expanded(
                child: InkWell(
                  onTap: i < data.week.length
                      ? () => setState(() => _selectedDay = i)
                      : null,
                  child: Column(
                    children: [
                      Container(
                        height: peak <= 0 || !amounts[i].isFinite
                            ? 4
                            : 4 + 76 * (amounts[i] / peak).clamp(0.0, 1.0),
                        margin: const EdgeInsets.symmetric(horizontal: 3),
                        decoration: BoxDecoration(
                          color: i >= data.week.length
                              ? Colors.grey.shade200
                              : (i == selected || i == data.week.length - 1
                                    ? AppColors.primary
                                    : AppColors.primaryContainer),
                          borderRadius: BorderRadius.circular(5),
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        material.narrowWeekdays[DateTime(
                              start.year,
                              start.month,
                              start.day + i,
                            ).weekday %
                            7],
                        maxLines: 1,
                        overflow: TextOverflow.ellipsis,
                        style: const TextStyle(fontSize: 11),
                      ),
                    ],
                  ),
                ),
              ),
          ],
        ),
        if (selected != null && selected < data.week.length)
          Text(
            '${data.week[selected].businessDate}: AFN ${data.week[selected].total.compact}',
          ),
      ],
    );
  }

  Widget _quickSection(BuildContext context, MobileRegistration? user) =>
      Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const SizedBox(height: 16),
          Text(
            ModuleStrings.of(context).quickAccess,
            style: Theme.of(context).textTheme.titleMedium
                ?.copyWith(fontWeight: FontWeight.w700),
          ),
          const SizedBox(height: 8),
          _quickActions(context, user),
        ],
      );

  Widget _quickActions(BuildContext context, MobileRegistration? user) {
    final p = user?.permissions ?? const <String>[];
    final links = [
      (
        Icons.point_of_sale_rounded,
        _local(context, 'New sale', 'فروش جدید', 'نوی پلور'),
        1,
        null,
        p.contains('pos.sell'),
      ),
      (
        Icons.qr_code_scanner_rounded,
        _local(context, 'Scan', 'اسکن', 'سکن'),
        1,
        'Scan',
        p.contains('pos.sell'),
      ),
      (
        Icons.local_shipping_outlined,
        _local(context, 'Receive', 'دریافت', 'ترلاسه کول'),
        4,
        'Purchases',
        p.contains('purchases.manage'),
      ),
      (
        Icons.account_balance_wallet_outlined,
        _local(context, 'Accounts', 'حساب‌ها', 'حسابونه'),
        4,
        'Customers',
        p.contains('customers.manage') || p.contains('pos.sell'),
      ),
    ];
    return LayoutBuilder(
      builder: (context, constraints) {
        final columns =
            constraints.maxWidth < 350 ||
                MediaQuery.textScalerOf(context).scale(14) > 20
            ? 2
            : 4;
        return GridView.count(
          shrinkWrap: true,
          physics: const NeverScrollableScrollPhysics(),
          crossAxisCount: columns,
          mainAxisSpacing: 8,
          crossAxisSpacing: 8,
          mainAxisExtent:
              108 +
              (MediaQuery.textScalerOf(context).scale(14) - 14).clamp(
                    0.0,
                    50.0,
                  ) *
                  3,
          children: [
            for (final link in links)
              Card(
                child: InkWell(
                  onTap: link.$5
                      ? () => widget.onNavigate(link.$3, link.$4)
                      : null,
                  child: Padding(
                    padding: const EdgeInsets.all(6),
                    child: Column(
                      mainAxisAlignment: MainAxisAlignment.center,
                      children: [
                        Icon(
                          link.$1,
                          color: link.$5 ? AppColors.primary : Colors.blueGrey,
                          size: 26,
                        ),
                        const SizedBox(height: 6),
                        Text(
                          link.$2,
                          textAlign: TextAlign.center,
                          maxLines: 2,
                          overflow: TextOverflow.ellipsis,
                        ),
                      ],
                    ),
                  ),
                ),
              ),
          ],
        );
      },
    );
  }
}

class _Metric extends StatelessWidget {
  const _Metric({
    required this.label,
    required this.value,
    required this.detail,
    required this.onTap,
  });
  final String label;
  final String value;
  final String detail;
  final VoidCallback? onTap;
  @override
  Widget build(BuildContext context) => Card(
    child: InkWell(
      onTap: onTap,
      child: Padding(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(label),
            const SizedBox(height: 6),
            Text(
              value,
              style: Theme.of(context).textTheme.titleLarge
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            Text(detail, style: Theme.of(context).textTheme.bodySmall),
          ],
        ),
      ),
    ),
  );
}
