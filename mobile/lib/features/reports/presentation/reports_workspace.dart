import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/finance/data/finance_repository.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/reports/data/report_analytics_repository.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

enum _Kind { sales, profit, stock, expiry, aging, closing }

String _t(BuildContext c, String en, String fa, String ps) =>
    medicineText(c, en, fa, ps);

class ReportsWorkspace extends ConsumerWidget {
  const ReportsWorkspace({super.key});
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final s = ModuleStrings.of(context);
    return ref
        .watch(mobileRegistrationProvider)
        .when(
          loading: () => const LinearProgressIndicator(),
          error: (error, _) => AppErrorView(
            failure: classifyFailure(error),
            onRetry: () => ref.invalidate(mobileRegistrationProvider),
          ),
          data: (user) {
            if (user == null) return Text(s.registerToViewReports);
            if (!user.permissions.contains('reports.view')) {
              return Text(AppStrings.of(context).catalogPermissionDenied);
            }
            return ref
                .watch(pharmacyDatabaseProvider)
                .when(
                  loading: () => const LinearProgressIndicator(),
                  error: (error, _) =>
                      AppErrorView(failure: classifyFailure(error)),
                  data: (db) => _ReportsBody(
                    key: ValueKey((db, user.userId)),
                    db: db,
                    user: user,
                  ),
                );
          },
        );
  }
}

class _ReportsBody extends StatefulWidget {
  const _ReportsBody({required this.db, required this.user, super.key});
  final PharmacyDatabase db;
  final MobileRegistration user;
  @override
  State<_ReportsBody> createState() => _ReportsBodyState();
}

class _ReportsBodyState extends State<_ReportsBody> {
  int selected = 1;
  late ReportPeriod period;
  late Future<List<ReportSales>> future;
  _Kind? kind;
  Future<ReportStock>? stock;
  Future<ReportAging>? aging;
  Future<List<ReportClosing>>? closing;
  Future<Map<String, String>>? names;
  int closingPage = 0;
  bool get canClose => widget.user.permissions.any(
    (p) => [
      'daily_closing.perform',
      'daily_closing.approve',
      'accounting.manage',
    ].contains(p),
  );
  bool get canCost => widget.user.permissions.any(
    (p) => [
      'inventory.manage',
      'inventory.adjust',
      'accounting.manage',
    ].contains(p),
  );
  ReportAnalyticsRepository get repo => ReportAnalyticsRepository(widget.db);

  @override
  void initState() {
    super.initState();
    period = _preset(1);
    _load();
  }

  ReportPeriod _preset(int index) {
    final now = DateTime.now();
    return ReportPeriod(switch (index) {
      0 => now,
      1 => DateTime(now.year, now.month, now.day - ((now.weekday + 1) % 7)),
      _ => DateTime(now.year, now.month),
    }, now);
  }

  void _load() {
    future = Future.wait([repo.sales(period), repo.sales(period.previous)]);
    stock = null;
    aging = null;
    closing = null;
    names = null;
    closingPage = 0;
    if (kind != null) _detail(kind!);
  }

  void _detail(_Kind k) {
    kind = k;
    if (k == _Kind.stock || k == _Kind.expiry) {
      stock = repo.stock(DateTime.now());
    }
    if (k == _Kind.aging) aging = repo.aging(DateTime.now());
    if (k == _Kind.closing && canClose) {
      closing = repo.closings(period, page: closingPage);
    }
    if (k == _Kind.profit) {
      names = () async {
        final rows = await widget.db
            .customSelect('SELECT id,brand_name,sale_unit FROM local_medicines')
            .get();
        return {
          for (final row in rows)
            row.read<String>(
              'id',
            ): '${row.read<String>('brand_name')} · ${row.read<String>('sale_unit')}',
        };
      }();
    }
  }

  Future<void> _custom() async {
    final now = DateTime.now();
    final first = DateTime(now.year - 5, 1, 1);
    final range = await showDateRangePicker(
      context: context,
      firstDate: first,
      lastDate: now,
      initialDateRange: DateTimeRange(start: period.start, end: period.end),
    );
    if (!mounted || range == null) return;
    try {
      final next = ReportPeriod(range.start, range.end);
      setState(() {
        selected = 3;
        period = next;
        _load();
      });
    } on ArgumentError {
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            _t(
              context,
              'Choose at most 366 days.',
              'حداکثر ۳۶۶ روز انتخاب کنید.',
              'تر ۳۶۶ ورځو وټاکئ.',
            ),
          ),
        ),
      );
    }
  }

  String _title(_Kind k) => switch (k) {
    _Kind.sales => _t(context, 'Sales', 'فروشات', 'پلور'),
    _Kind.profit => _t(context, 'Gross profit', 'سود ناخالص', 'ناخالصه ګټه'),
    _Kind.stock => _t(context, 'Stock value', 'ارزش موجودی', 'د زېرمې ارزښت'),
    _Kind.expiry => _t(context, 'Expiry risk', 'خطر انقضا', 'د پای نېټې خطر'),
    _Kind.aging => _t(
      context,
      'Customers owe',
      'قرض مشتریان',
      'د پېرېدونکو پور',
    ),
    _Kind.closing => _t(context, 'Daily closing', 'بستن روزانه', 'ورځنی تړل'),
  };
  String _subtitle(_Kind k) => switch (k) {
    _Kind.sales => _t(
      context,
      'By day, cashier, payment',
      'بر اساس روز، صندوقدار و پرداخت',
      'د ورځې، صندوقدار او تادیې له مخې',
    ),
    _Kind.profit => _t(
      context,
      'Margin and product movement',
      'حاشیه سود و حرکت اقلام',
      'د ګټې کچه او د توکو خوځښت',
    ),
    _Kind.stock => _t(
      context,
      'At cost and at sale price',
      'به قیمت خرید و فروش',
      'د پېر او پلور په بیه',
    ),
    _Kind.expiry => _t(
      context,
      'Expired and near expiry',
      'منقضی و نزدیک انقضا',
      'منقضي او نږدې پای',
    ),
    _Kind.aging => _t(
      context,
      'Aging 30 / 60 / 90 days',
      'عمر قرض ۳۰ / ۶۰ / ۹۰ روز',
      'پور ۳۰ / ۶۰ / ۹۰ ورځې',
    ),
    _Kind.closing => _t(
      context,
      'Cash count vs system',
      'شمارش نقد در مقابل سیستم',
      'نغدي شمېر او سیستم',
    ),
  };
  IconData _icon(_Kind k) => switch (k) {
    _Kind.sales => Icons.bar_chart_rounded,
    _Kind.profit => Icons.account_balance_wallet_outlined,
    _Kind.stock => Icons.inventory_2_outlined,
    _Kind.expiry => Icons.schedule_outlined,
    _Kind.aging => Icons.people_outline,
    _Kind.closing => Icons.fact_check_outlined,
  };

  Widget _value(String label, String value, {String? detail, Color? color}) =>
      DarmaltoonCard(
        padding: const EdgeInsets.all(12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(label, style: Theme.of(context).textTheme.bodySmall),
            Text(
              value,
              style: Theme.of(context).textTheme.titleLarge
                  ?.copyWith(fontWeight: FontWeight.w800, color: color),
            ),
            if (detail != null)
              Text(detail, style: Theme.of(context).textTheme.bodySmall),
          ],
        ),
      );
  String _change(FixedDecimal? current, FixedDecimal? previous) {
    if (current == null || previous == null || !previous.isPositive) return '—';
    final pct =
        (double.parse(current.compact) / double.parse(previous.compact) - 1) *
        100;
    return '${pct >= 0 ? '+' : ''}${pct.toStringAsFixed(1)}%';
  }

  Widget _summary(ReportSales current, ReportSales previous) {
    final amounts = current.currencies.isEmpty
        ? {'AFN': ReportMoney()}
        : current.currencies;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final entry in amounts.entries) ...[
          LayoutBuilder(
            builder: (context, c) {
              final cols =
                  c.maxWidth >= 310 &&
                      MediaQuery.textScalerOf(context).scale(14) < 19
                  ? 3
                  : 1;
              final m = entry.value, b = previous.currencies[entry.key];
              final showProfit = canCost;
              final compare = current.complete && previous.complete;
              final changeLabel = _t(
                context,
                'vs previous period',
                'نسبت به دوره قبل',
                'له تېرې مودې سره',
              );
              return Wrap(
                spacing: 6,
                runSpacing: 6,
                children: [
                  for (final card in [
                    _value(
                      _t(context, 'Sales', 'فروشات', 'پلور'),
                      '${entry.key} ${m.total.compact}',
                      detail: compare
                          ? '${_change(m.total, b?.total)} $changeLabel'
                          : null,
                    ),
                    _value(
                      _t(context, 'Gross profit', 'سود ناخالص', 'ناخالصه ګټه'),
                      !showProfit || m.gross == null
                          ? '—'
                          : '${entry.key} ${m.gross!.compact}',
                      detail: showProfit && compare
                          ? '${_change(m.gross, b?.gross)} $changeLabel'
                          : null,
                    ),
                    _value(
                      _t(context, 'Margin', 'حاشیه سود', 'د ګټې کچه'),
                      !showProfit || m.margin == null
                          ? '—'
                          : '${m.margin!.toStringAsFixed(1)}%',
                      detail:
                          showProfit &&
                              compare &&
                              m.margin != null &&
                              b?.margin != null
                          ? '${(m.margin! - b!.margin!).toStringAsFixed(1)} pp'
                          : null,
                    ),
                  ])
                    SizedBox(
                      width: (c.maxWidth - (cols - 1) * 6) / cols,
                      child: card,
                    ),
                ],
              );
            },
          ),
        ],
        Text(
          current.complete
              ? _t(
                  context,
                  'Synced sales plus local sales not yet reflected.',
                  'فروش همگام‌شده به علاوه فروش محلی ثبت‌نشده.',
                  'همغږي شوي پلورونه او لا نه ثبت شوي ځايي پلورونه.',
                )
              : _t(
                  context,
                  'Partial cache — not a complete pharmacy total.',
                  'حافظه ناقص — جمع کامل دواخانه نیست.',
                  'نا بشپړه زېرمه — د درملتون بشپړ جمع نه ده.',
                ),
        ),
        Text(
          '${_t(context, 'Local-only sales', 'فروش صرفاً محلی', 'یوازې ځايي پلور')}: ${current.localOnly} · ${_t(context, 'Rejected (excluded)', 'رد شده (حذف از جمع)', 'رد شوي (له جمع بهر)')}: ${current.rejected}',
        ),
        if (current.asOf != null)
          Text(
            '${_t(context, 'Sales cache updated', 'به‌روزرسانی فروش', 'د پلور تازه کول')}: ${MaterialLocalizations.of(context).formatShortDate(current.asOf!)} ${TimeOfDay.fromDateTime(current.asOf!).format(context)}',
          ),
      ],
    );
  }

  Widget _breakdown(
    String title,
    Map<String, FixedDecimal> data, {
    String prefix = 'AFN ',
    Map<String, String>? labels,
  }) {
    final sorted = data.entries.toList()
      ..sort((a, b) => b.value.compareTo(a.value));
    return DarmaltoonCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(title, style: Theme.of(context).textTheme.titleMedium),
          if (sorted.isEmpty) Text('—'),
          for (final row in sorted.take(20))
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 5),
              child: Wrap(
                alignment: WrapAlignment.spaceBetween,
                children: [
                  Text(labels?[row.key] ?? row.key),
                  Text(
                    '$prefix${row.value.compact}',
                    style: const TextStyle(fontWeight: FontWeight.w700),
                  ),
                ],
              ),
            ),
          if (sorted.length > 20)
            Text(_t(context, 'Top 20 shown', '۲۰ مورد اول', 'لومړي ۲۰')),
        ],
      ),
    );
  }

  Widget _sales(ReportSales data) {
    final max = data.byDay.values.fold<double>(
      0,
      (v, a) => double.parse(a.compact) > v ? double.parse(a.compact) : v,
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        DarmaltoonCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                _t(
                  context,
                  'Daily sales · AFN',
                  'فروش روزانه · AFN',
                  'ورځنی پلور · AFN',
                ),
                style: Theme.of(context).textTheme.titleMedium,
              ),
              for (final day in data.trend)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 4),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Wrap(
                        alignment: WrapAlignment.spaceBetween,
                        children: [
                          Text(day.businessDate),
                          Text(day.total.compact),
                        ],
                      ),
                      LinearProgressIndicator(
                        value: max == 0
                            ? 0
                            : double.parse(day.total.compact) / max,
                      ),
                    ],
                  ),
                ),
            ],
          ),
        ),
        _breakdown(
          _t(
            context,
            'Sales by cashier ID · AFN',
            'فروش بر اساس شناسه صندوقدار · AFN',
            'د صندوقدار د پېژند له مخې · AFN',
          ),
          data.byCashier,
        ),
        if (data.unknownCashChange > 0)
          Text(
            _t(
              context,
              'Cash amounts excluded for ${data.unknownCashChange} older sales with unknown change.',
              'نقد ${data.unknownCashChange} فروش قدیمی با پول باقی نامعلوم شامل نیست.',
              'د ${data.unknownCashChange} زړو پلورونو نغدي پیسې د نامعلوم پاتې پیسو له امله شاملې نه دي.',
            ),
          ),
        _breakdown(
          _t(
            context,
            'Recorded POS payments · AFN',
            'پرداخت‌های ثبت‌شده فروش · AFN',
            'ثبت شوې پلوري تادیې · AFN',
          ),
          data.byPayment,
        ),
        Text(
          _t(
            context,
            'Payment breakdown is not a cash ledger; later customer settlements are excluded.',
            'جزئیات پرداخت دفتر نقد نیست؛ تصفیه بعدی مشتری شامل نیست.',
            'د تادیې تفصیل نغدي دفتر نه دی؛ وروسته تصفیه پکې نشته.',
          ),
        ),
      ],
    );
  }

  Widget _profit(ReportSales data) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          _t(
            context,
            'Gross profit = sales less tax and recorded product cost. Returns, expenses and ledger adjustments are not included; this is not net profit.',
            'سود ناخالص = فروش منهای مالیه و قیمت خرید ثبت‌شده. برگشت، مصارف و تعدیلات شامل نیست.',
            'ناخالصه ګټه = پلور منفي مالیه او ثبت شوی لګښت. بېرته ستنول، مصرف او تعدیلات پکې نشته.',
          ),
        ),
        if (canCost)
          for (final e in data.currencies.entries)
            _value(
              '${e.key} · ${_t(context, 'Sales with missing cost or tax', 'فروش فاقد قیمت خرید یا مالیه', 'بې لګښت یا مالیې پلور')}',
              e.value.unknownCost.toString(),
            ),
        FutureBuilder<Map<String, String>>(
          future: names,
          builder: (context, snapshot) {
            if (!snapshot.hasData) return const LinearProgressIndicator();
            final sorted = data.quantities.entries.toList()
              ..sort((a, b) => a.value.compareTo(b.value));
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                _breakdown(
                  _t(
                    context,
                    'Top sold products (sale units)',
                    'پرفروش‌ترین اقلام (واحد فروش)',
                    'ډېر پلورل شوي توکي (د پلور واحد)',
                  ),
                  data.quantities,
                  prefix: '',
                  labels: snapshot.data,
                ),
                DarmaltoonCard(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text(
                        _t(
                          context,
                          'Lowest positive sales quantities',
                          'کمترین مقدار فروش مثبت',
                          'تر ټولو لږ مثبت پلور',
                        ),
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      for (final row in sorted.take(10))
                        Wrap(
                          alignment: WrapAlignment.spaceBetween,
                          children: [
                            Text(snapshot.data![row.key] ?? row.key),
                            Text(row.value.compact),
                          ],
                        ),
                    ],
                  ),
                ),
                Text(
                  _t(
                    context,
                    'Ranks use each product’s sale units, not equivalent package sizes. Products with zero sales are not ranked. Missing line details: ${data.unknownProducts}.',
                    'رتبه بر اساس واحد فروش هر قلم است؛ اقلام بدون فروش شامل نیستند. جزئیات ناقص: ${data.unknownProducts}.',
                    'رتبه د هر توکي د پلور واحد له مخې ده؛ بې پلوره توکي پکې نشته. نیمګړي تفصیل: ${data.unknownProducts}.',
                  ),
                ),
              ],
            );
          },
        ),
      ],
    );
  }

  Widget _stock(bool expiry) => FutureBuilder<ReportStock>(
    future: stock,
    builder: (context, s) {
      if (s.hasError) {
        return Text(
          _t(
            context,
            'Unable to load inventory',
            'بارگیری موجودی ناکام شد',
            'زېرمه پورته نه شوه',
          ),
        );
      }
      if (!s.hasData) return const LinearProgressIndicator();
      final d = s.data!;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _t(
              context,
              'Current cached stock, not a historical date-range valuation.',
              'موجودی فعلی محلی، نه ارزش تاریخی دوره.',
              'اوسنۍ ځايي زېرمه، نه د تېرې مودې ارزښت.',
            ),
          ),
          if (expiry) ...[
            _value(
              _t(context, 'Expired batches', 'بچ منقضی', 'منقضي بستې'),
              d.expiredBatches.toString(),
              color: AppColors.danger,
            ),
            if (canCost) ...[
              _value(
                _t(
                  context,
                  'Expired acquisition value',
                  'ارزش خرید منقضی',
                  'منقضي پېر ارزښت',
                ),
                'AFN ${d.expired.compact}',
              ),
              _value(
                _t(context, 'Within 30 days', 'تا ۳۰ روز', 'تر ۳۰ ورځو'),
                'AFN ${d.near30.compact}',
              ),
              _value(
                _t(
                  context,
                  'Within 90 days (includes 30)',
                  'تا ۹۰ روز (شامل ۳۰)',
                  'تر ۹۰ ورځو (۳۰ پکې دي)',
                ),
                'AFN ${d.near90.compact}',
              ),
            ],
            Text(
              _t(
                context,
                'Acquisition value at risk; not posted expiry losses. Segregate expired stock.',
                'ارزش خرید در خطر، نه زیان ثبت‌شده. دواهای منقضی را جدا کنید.',
                'د خطر پېر ارزښت، نه ثبت شوی زیان. منقضي درمل جلا کړئ.',
              ),
            ),
          ] else ...[
            _value(
              _t(context, 'Sellable batches', 'بچ قابل فروش', 'د پلور وړ بستې'),
              d.sellableBatches.toString(),
            ),
            if (canCost)
              _value(
                _t(
                  context,
                  'At acquisition cost',
                  'به قیمت خرید',
                  'د پېر په بیه',
                ),
                'AFN ${d.cost.compact}',
              ),
            _value(
              _t(context, 'At sale price', 'به قیمت فروش', 'د پلور په بیه'),
              'AFN ${d.retail.compact}',
            ),
          ],
        ],
      );
    },
  );

  Widget _aging() => FutureBuilder<ReportAging>(
    future: aging,
    builder: (context, s) {
      if (s.hasError) {
        return Text(
          _t(
            context,
            'Unable to load receivables',
            'بارگیری مطالبات ناکام شد',
            'پورونه پورته نه شول',
          ),
        );
      }
      if (!s.hasData) return const LinearProgressIndicator();
      final data = s.data!;
      if (!data.complete) {
        return Text(
          _t(
            context,
            'Complete sales synchronization first.',
            'ابتدا همگام‌سازی فروش را تکمیل کنید.',
            'لومړی د پلور همغږي بشپړه کړئ.',
          ),
        );
      }
      final values = data.amounts.isEmpty
          ? {'AFN': List.filled(5, FixedDecimal.zero)}
          : data.amounts;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _t(
              context,
              'Current unpaid sale balances aged by business date, not selected report dates or contractual due dates.',
              'مانده فعلی فروش بر اساس تاریخ فروش، نه تاریخ سررسید یا دوره انتخابی.',
              'د پلور پاتې حساب د پلور نېټې له مخې دی، نه د ټاکلې مودې یا سررسید.',
            ),
          ),
          if (data.asOf != null)
            Text(
              '${_t(context, 'Sales cache updated', 'به‌روزرسانی فروش', 'د پلور تازه کول')}: ${MaterialLocalizations.of(context).formatShortDate(data.asOf!)}',
            ),
          for (final e in values.entries) ...[
            _value(
              _t(context, 'Total outstanding', 'مجموع باقی', 'ټول پاتې پور'),
              '${e.key} ${e.value.fold(FixedDecimal.zero, (a, b) => a + b).compact}',
            ),
            for (var i = 0; i < 5; i++)
              _value(
                ['0–30', '31–60', '61–90', '90+', '?'][i],
                '${e.key} ${e.value[i].compact}',
              ),
          ],
        ],
      );
    },
  );

  Widget _closing() => !canClose
      ? Text(AppStrings.of(context).catalogPermissionDenied)
      : FutureBuilder<List<ReportClosing>>(
          future: closing,
          builder: (context, s) {
            if (s.hasError) {
              return Text(
                _t(
                  context,
                  'Unable to load closing records',
                  'بارگیری بستن روزانه ناکام شد',
                  'ورځني تړل پورته نه شول',
                ),
              );
            }
            if (!s.hasData) return const LinearProgressIndicator();
            final rows = s.data!;
            final url = financeWebUrl(widget.user.cloudBaseUrl, [
              'daily-closing',
            ]);
            return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  _t(
                    context,
                    'Cached closing records. No local cash count or closing action is posted.',
                    'سوابق بستن روزانه محلی؛ هیچ ثبت نقد یا بستن محلی انجام نمی‌شود.',
                    'ځايي تړلو سوابق؛ ځايي نغدي ثبت یا تړل نه کېږي.',
                  ),
                ),
                if (rows.isEmpty)
                  Text(
                    _t(
                      context,
                      'No cached closing records for this period.',
                      'سابقه محلی در این دوره نیست.',
                      'په دې موده کې ځايي سوابق نشته.',
                    ),
                  ),
                for (final row in rows.take(30))
                  DarmaltoonCard(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          '${row.location} · ${row.date}',
                          style: const TextStyle(fontWeight: FontWeight.w700),
                        ),
                        Text(row.status),
                        Text(
                          '${_t(context, 'Expected cash', 'نقد متوقع', 'تمه شوې نغدي')}: AFN ${row.expected}',
                        ),
                        Text(
                          '${_t(context, 'Counted cash', 'نقد شمارش‌شده', 'شمېرل شوې نغدي')}: ${row.counted ?? '—'}',
                        ),
                        Text(
                          '${_t(context, 'Variance', 'تفاوت', 'توپیر')}: ${row.variance ?? '—'}',
                        ),
                      ],
                    ),
                  ),
                Wrap(
                  children: [
                    IconButton(
                      tooltip: ModuleStrings.of(context).previousPage,
                      onPressed: closingPage == 0
                          ? null
                          : () => setState(() {
                              closingPage--;
                              _detail(_Kind.closing);
                            }),
                      icon: const Icon(Icons.chevron_left),
                    ),
                    IconButton(
                      tooltip: ModuleStrings.of(context).nextPage,
                      onPressed: rows.length <= 30
                          ? null
                          : () => setState(() {
                              closingPage++;
                              _detail(_Kind.closing);
                            }),
                      icon: const Icon(Icons.chevron_right),
                    ),
                  ],
                ),
                if (url != null &&
                    widget.user.permissions.contains('daily_closing.perform'))
                  OutlinedButton(
                    onPressed: () async {
                      try {
                        if (await launchUrl(
                          url,
                          mode: LaunchMode.externalApplication,
                        )) {
                          return;
                        }
                      } catch (error) {
                        reportAppFailure(FailureArea.reports, error);
                      }
                      if (context.mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(
                          SnackBar(
                            content: Text(
                              _t(
                                context,
                                'Unable to open web closing',
                                'باز کردن وب ناکام شد',
                                'وېب خلاص نه شو',
                              ),
                            ),
                          ),
                        );
                      }
                    },
                    child: Text(
                      _t(
                        context,
                        'Open web daily closing',
                        'بستن روزانه وب',
                        'ورځنی تړل په وېب کې',
                      ),
                    ),
                  ),
              ],
            );
          },
        );

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            if (kind != null)
              IconButton(
                tooltip: s.back,
                onPressed: () => setState(() => kind = null),
                icon: const Icon(Icons.arrow_back),
              ),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(widget.user.tenantName),
                  Text(
                    kind == null ? s.reports : _title(kind!),
                    style: Theme.of(context).textTheme.headlineSmall
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                ],
              ),
            ),
            IconButton(
              tooltip: s.refresh,
              onPressed: () => setState(_load),
              icon: const Icon(Icons.refresh),
            ),
          ],
        ),
        Wrap(
          spacing: 6,
          runSpacing: 4,
          children: [
            for (final (i, label) in [
              (0, s.today),
              (1, _t(context, 'This week', 'این هفته', 'دا اوونۍ')),
              (2, _t(context, 'Month', 'ماه', 'میاشت')),
              (3, _t(context, 'Custom', 'دلخواه', 'د خوښې موده')),
            ])
              ChoiceChip(
                label: Text(label),
                selected: selected == i,
                onSelected: (_) {
                  if (i == 3) {
                    _custom();
                  } else {
                    setState(() {
                      selected = i;
                      period = _preset(i);
                      _load();
                    });
                  }
                },
              ),
          ],
        ),
        Text('${period.from} — ${period.to}'),
        const SizedBox(height: 8),
        FutureBuilder<List<ReportSales>>(
          future: future,
          builder: (context, snapshot) {
            if (snapshot.connectionState != ConnectionState.done) {
              return const LinearProgressIndicator();
            }
            if (snapshot.hasError) {
              return AppErrorView(failure: classifyFailure(snapshot.error!));
            }
            final data = snapshot.data!;
            if (kind == null) {
              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  _summary(data[0], data[1]),
                  LayoutBuilder(
                    builder: (context, c) {
                      final cols =
                          c.maxWidth >= 300 &&
                              MediaQuery.textScalerOf(context).scale(14) < 19
                          ? 2
                          : 1;
                      return Wrap(
                        spacing: 8,
                        runSpacing: 8,
                        children: [
                          for (final k in _Kind.values)
                            if (k != _Kind.closing || canClose)
                              SizedBox(
                                width: (c.maxWidth - (cols - 1) * 8) / cols,
                                child: DarmaltoonCard(
                                  padding: const EdgeInsets.all(12),
                                  child: InkWell(
                                    onTap: () => setState(() => _detail(k)),
                                    child: Column(
                                      crossAxisAlignment:
                                          CrossAxisAlignment.start,
                                      children: [
                                        CircleAvatar(
                                          backgroundColor:
                                              AppColors.primaryContainer,
                                          foregroundColor: AppColors.primary,
                                          child: Icon(_icon(k)),
                                        ),
                                        const SizedBox(height: 8),
                                        Text(
                                          _title(k),
                                          style: const TextStyle(
                                            fontWeight: FontWeight.w800,
                                          ),
                                        ),
                                        Text(
                                          _subtitle(k),
                                          style: Theme.of(context)
                                              .textTheme
                                              .bodySmall,
                                        ),
                                      ],
                                    ),
                                  ),
                                ),
                              ),
                        ],
                      );
                    },
                  ),
                ],
              );
            }
            return switch (kind!) {
              _Kind.sales => Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [_summary(data[0], data[1]), _sales(data[0])],
              ),
              _Kind.profit => Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [_summary(data[0], data[1]), _profit(data[0])],
              ),
              _Kind.stock => _stock(false),
              _Kind.expiry => _stock(true),
              _Kind.aging => _aging(),
              _Kind.closing => _closing(),
            };
          },
        ),
      ],
    );
  }
}
