import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_authorizer.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/catalog/data/inventory_workspace_repository.dart';
import 'package:businessos_pharmacy/features/catalog/data/mobile_writeoff_queue.dart';
import 'package:businessos_pharmacy/features/catalog/data/offline_catalog_browser.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_catalog_repository.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class StockWorkspace extends ConsumerWidget {
  const StockWorkspace({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final s = ModuleStrings.of(context);
    return ref
        .watch(mobileRegistrationProvider)
        .when(
          loading: () => const LinearProgressIndicator(),
          error: (_, _) => Text(s.registerToViewStock),
          data: (user) {
            if (user == null) return Text(s.registerToViewStock);
            if (!user.permissions.any(
              (p) => [
                'pos.sell',
                'inventory.manage',
                'inventory.adjust',
              ].contains(p),
            )) {
              return Text(s.stockNotPermitted);
            }
            return ref
                .watch(pharmacyDatabaseProvider)
                .when(
                  loading: () => const LinearProgressIndicator(),
                  error: (_, _) => Text(s.stockNotPermitted),
                  data: (db) => _StockBody(
                    key: ValueKey((db, user.userId)),
                    db: db,
                    user: user,
                  ),
                );
          },
        );
  }
}

class _StockData {
  const _StockData({
    required this.locations,
    this.stock,
    this.batches,
    this.storage,
    this.movements,
  });
  final Map<String, String> locations;
  final MedicineCatalogPage? stock;
  final InventoryBatchPage? batches;
  final List<StorageSummary>? storage;
  final List<StockSaleMovement>? movements;
}

class _StockBody extends ConsumerStatefulWidget {
  const _StockBody({required this.db, required this.user, super.key});
  final PharmacyDatabase db;
  final MobileRegistration user;
  @override
  ConsumerState<_StockBody> createState() => _StockBodyState();
}

class _StockBodyState extends ConsumerState<_StockBody> {
  final _search = TextEditingController();
  Timer? _debounce;
  int _tab = 0;
  int _page = 0;
  String? _location;
  InventoryExpiryBand? _band;
  MedicineFilter _stockFilter = MedicineFilter.all;
  late Future<_StockData> _future;
  bool _queuingWriteoff = false;

  bool get _canSeeCost =>
      widget.user.permissions.contains('inventory.manage') ||
      widget.user.permissions.contains('inventory.adjust');

  @override
  void initState() {
    super.initState();
    _reload();
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  void _reload() {
    _future = _load(_tab, _page, _location, _search.text, _band, _stockFilter);
  }

  Future<_StockData> _load(
    int tab,
    int page,
    String? location,
    String search,
    InventoryExpiryBand? band,
    MedicineFilter stockFilter,
  ) async {
    final browser = OfflineCatalogBrowser(widget.db);
    final repo = InventoryWorkspaceRepository(widget.db);
    final locations = await repo.locationNames();
    final selected = locations.containsKey(location) ? location : null;
    return _StockData(
      locations: locations,
      stock: tab == 0
          ? await MedicineCatalogRepository(widget.db).load(
              location: selected,
              search: search,
              filter: stockFilter,
              page: page,
              lowThreshold: widget.user.lowStockThreshold,
              nearExpiryDays: widget.user.nearExpiryDays,
            )
          : null,
      batches: tab == 1 || tab == 2
          ? await repo.load(
              location: selected,
              search: search,
              expiryOnly: tab == 2,
              band: tab == 2 ? band : null,
              page: page,
            )
          : null,
      storage: tab == 3 ? await repo.storage() : null,
      movements: tab == 4
          ? await browser.recentSaleMovements(locationId: selected, limit: 100)
          : null,
    );
  }

  void _change(VoidCallback action) {
    _debounce?.cancel();
    setState(() {
      action();
      _page = 0;
      _reload();
    });
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    return FutureBuilder<_StockData>(
      future: _future,
      builder: (context, snapshot) {
        final data = snapshot.connectionState == ConnectionState.done
            ? snapshot.data
            : null;
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(widget.user.tenantName),
                      Text(
                        s.moduleInventory,
                        style: Theme.of(context).textTheme.headlineSmall
                            ?.copyWith(fontWeight: FontWeight.w800),
                      ),
                    ],
                  ),
                ),
                IconButton(
                  tooltip: s.refresh,
                  onPressed: () => setState(_reload),
                  icon: const Icon(Icons.refresh),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 6,
              runSpacing: 4,
              children: [
                for (final (i, label) in [
                  (0, s.tabStock),
                  (1, s.tabBatches),
                  (2, s.tabExpiry),
                  (3, s.tabStorage),
                  (
                    4,
                    medicineText(
                      context,
                      'Movements',
                      'حرکات موجودی',
                      'د زېرمې خوځښتونه',
                    ),
                  ),
                ])
                  ChoiceChip(
                    label: Text(label),
                    selected: _tab == i,
                    onSelected: (_) => _change(() {
                      _tab = i;
                      _band = null;
                    }),
                  ),
              ],
            ),
            const SizedBox(height: 8),
            if (_tab != 3 && data != null)
              DropdownButtonFormField<String>(
                key: ValueKey(_location),
                initialValue: data.locations.containsKey(_location)
                    ? _location!
                    : '',
                isExpanded: true,
                decoration: InputDecoration(labelText: s.location),
                items: [
                  DropdownMenuItem(value: '', child: Text(s.allLocations)),
                  for (final id in data.locations.keys)
                    DropdownMenuItem(
                      value: id,
                      child: Text(
                        data.locations[id]!,
                        overflow: TextOverflow.ellipsis,
                      ),
                    ),
                ],
                onChanged: (value) => _change(
                  () =>
                      _location = value == null || value.isEmpty ? null : value,
                ),
              ),
            if (_tab < 3) ...[
              const SizedBox(height: 8),
              TextField(
                controller: _search,
                decoration: InputDecoration(
                  prefixIcon: const Icon(Icons.search),
                  hintText: s.searchMedicine,
                ),
                onSubmitted: (_) => _change(() {}),
                onChanged: (_) {
                  _debounce?.cancel();
                  _debounce = Timer(const Duration(milliseconds: 250), () {
                    if (mounted) _change(() {});
                  });
                },
              ),
            ],
            const SizedBox(height: 10),
            if (snapshot.connectionState != ConnectionState.done)
              const LinearProgressIndicator()
            else if (snapshot.hasError)
              Text(
                medicineText(
                  context,
                  'Unable to load inventory. Refresh to retry.',
                  'بارگیری موجودی ناکام شد؛ دوباره تلاش کنید.',
                  'زېرمه پورته نه شوه؛ بیا هڅه وکړئ.',
                ),
              )
            else if (data != null) ...[
              if (_tab == 0)
                _stock(context, data.stock!)
              else if (_tab == 1 || _tab == 2)
                _batchList(context, data.batches!, data.locations)
              else if (_tab == 3)
                _storage(context, data.storage!, data.locations)
              else
                _movements(context, data.movements!, data.locations),
            ],
          ],
        );
      },
    );
  }

  Widget _pager(BuildContext context, int total, bool hasNext) {
    final s = ModuleStrings.of(context);
    return Wrap(
      alignment: WrapAlignment.center,
      crossAxisAlignment: WrapCrossAlignment.center,
      children: [
        IconButton(
          tooltip: s.previousPage,
          onPressed: _page == 0
              ? null
              : () => setState(() {
                  _page--;
                  _reload();
                }),
          icon: const Icon(Icons.chevron_left),
        ),
        Text('${s.pageNumber(_page + 1)} · $total'),
        IconButton(
          tooltip: s.nextPage,
          onPressed: !hasNext
              ? null
              : () => setState(() {
                  _page++;
                  _reload();
                }),
          icon: const Icon(Icons.chevron_right),
        ),
      ],
    );
  }

  Widget _stock(BuildContext context, MedicineCatalogPage data) {
    final s = ModuleStrings.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Wrap(
          spacing: 8,
          children: [
            ChoiceChip(
              label: Text('${s.metricMedicines} ${data.total}'),
              selected: _stockFilter == MedicineFilter.all,
              onSelected: (_) =>
                  _change(() => _stockFilter = MedicineFilter.all),
            ),
            ChoiceChip(
              label: Text('${s.lowStock} ${data.low}'),
              selected: _stockFilter == MedicineFilter.lowStock,
              onSelected: (_) =>
                  _change(() => _stockFilter = MedicineFilter.lowStock),
            ),
          ],
        ),
        if (data.items.isEmpty) Text(s.noMedicinesMatch),
        for (final m in data.items)
          DarmaltoonCard(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  m.brand,
                  style: const TextStyle(fontWeight: FontWeight.w800),
                ),
                Text(
                  [
                    m.generic,
                    m.strength,
                    m.form,
                  ].where((v) => v.isNotEmpty).join(' · '),
                ),
                Text(
                  '${m.available.compact} ${m.unit} · ${!m.available.isPositive
                      ? s.metricOutOfStock
                      : m.low
                      ? s.lowStock
                      : s.stock}',
                  style: TextStyle(
                    color: !m.available.isPositive
                        ? AppColors.danger
                        : m.low
                        ? AppColors.warning
                        : AppColors.success,
                  ),
                ),
              ],
            ),
          ),
        _pager(context, data.matching, data.hasNext),
      ],
    );
  }

  Widget _metric(
    BuildContext context,
    String label,
    ExpiryMetric value,
    Color color,
    InventoryExpiryBand band,
  ) {
    return InkWell(
      onTap: () => _change(() => _band = _band == band ? null : band),
      borderRadius: BorderRadius.circular(14),
      child: Container(
        padding: const EdgeInsets.all(12),
        decoration: BoxDecoration(
          color: color.withValues(alpha: 0.12),
          borderRadius: BorderRadius.circular(14),
          border: _band == band ? Border.all(color: color, width: 2) : null,
        ),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(label, style: const TextStyle(fontWeight: FontWeight.w700)),
            Text(
              '${value.count}',
              style: Theme.of(context).textTheme.titleLarge
                  ?.copyWith(fontWeight: FontWeight.w900),
            ),
            if (_canSeeCost) Text('AFN ${value.value.compact}'),
          ],
        ),
      ),
    );
  }

  Future<void> _queueWriteoff(InventoryBatchView batch) async {
    if (_queuingWriteoff) return;
    String reason = '';
    final approved = await showDialog<bool>(
      context: context,
      builder: (dialogContext) => AlertDialog(
        title: Text(
          medicineText(
            context,
            'Request expired stock write-off',
            'درخواست حذف موجودی منقضی',
            'د منقضي زېرمې د حذف غوښتنه',
          ),
        ),
        content: SingleChildScrollView(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                '${batch.medicine} · ${batch.number} · ${batch.quantity.compact} ${batch.unit}',
              ),
              Text(
                medicineText(
                  context,
                  'The entire batch quantity will be submitted. Stock changes only after server approval and synchronization.',
                  'تمام مقدار بچ ارسال می‌شود. تغییر موجودی پس از تایید سرور و همگام‌سازی است.',
                  'د ټولې بستې اندازه لېږل کېږي. زېرمه د سرور له تایید او همغږۍ وروسته بدلېږي.',
                ),
              ),
              TextFormField(
                maxLength: 500,
                onChanged: (value) => reason = value,
                decoration: InputDecoration(
                  labelText: medicineText(context, 'Reason', 'دلیل', 'دلیل'),
                ),
              ),
            ],
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: Text(MaterialLocalizations.of(context).cancelButtonLabel),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialogContext, true),
            child: Text(
              medicineText(
                context,
                'Queue request',
                'ثبت درخواست',
                'غوښتنه ثبت کړئ',
              ),
            ),
          ),
        ],
      ),
    );
    if (approved != true || !mounted) return;
    setState(() => _queuingWriteoff = true);
    try {
      final repo = ref.read(mobileRegistrationRepositoryProvider);
      final secure = ref.read(secureStoreProvider);
      await MobileWriteOffQueue(widget.db).enqueue(
        user: widget.user,
        batchId: batch.id,
        location: batch.location,
        expectedQuantity: batch.quantity,
        reason: reason,
        authorize: () async {
          final fresh = await repo.load();
          if (fresh == null ||
              fresh.tenantId != widget.user.tenantId ||
              fresh.userId != widget.user.userId ||
              fresh.activationId != widget.user.activationId ||
              !MobileWriteOffQueue.permitted(fresh)) {
            throw StateError('Registration or permissions changed.');
          }
          await OfflineLeaseAuthorizer(
            database: widget.db,
            registrationRepository: repo,
            secureStore: secure,
          ).assertCanTransact();
        },
      );
      if (mounted) setState(_reload);
    } catch (error) {
      reportAppFailure(FailureArea.inventory, error);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(
            content: Text(failureMessage(context, classifyFailure(error))),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _queuingWriteoff = false);
    }
  }

  Widget _batchList(
    BuildContext context,
    InventoryBatchPage data,
    Map<String, String> names,
  ) {
    final s = ModuleStrings.of(context);
    final expiry = _tab == 2;
    final expiredLabel = medicineText(
      context,
      'Expired — remove from sale',
      'منقضی — از فروش خارج کنید',
      'منقضي — له پلور څخه وباسئ',
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (expiry) ...[
          LayoutBuilder(
            builder: (context, constraints) {
              final columns =
                  constraints.maxWidth < 300 ||
                      MediaQuery.textScalerOf(context).scale(14) > 19
                  ? 1
                  : 3;
              return Wrap(
                spacing: 6,
                runSpacing: 6,
                children: [
                  for (final (label, metric, color, band) in [
                    (
                      s.expired,
                      data.expired,
                      AppColors.danger,
                      InventoryExpiryBand.expired,
                    ),
                    (
                      medicineText(
                        context,
                        '≤ 30 days',
                        'تا ۳۰ روز',
                        'تر ۳۰ ورځو',
                      ),
                      data.within30,
                      AppColors.warning,
                      InventoryExpiryBand.within30,
                    ),
                    (
                      medicineText(
                        context,
                        '≤ 90 days',
                        'تا ۹۰ روز',
                        'تر ۹۰ ورځو',
                      ),
                      data.within90,
                      AppColors.teal,
                      InventoryExpiryBand.within90,
                    ),
                  ])
                    SizedBox(
                      width:
                          (constraints.maxWidth - 6 * (columns - 1)) / columns,
                      child: _metric(context, label, metric, color, band),
                    ),
                ],
              );
            },
          ),
          if (_canSeeCost)
            Text(
              medicineText(
                context,
                'Acquisition value, not posted losses. The 90-day total includes the 30-day total.',
                'ارزش خرید، نه زیان ثبت‌شده. جمع ۹۰ روز شامل ۳۰ روز است.',
                'د پېر ارزښت، نه ثبت شوی زیان. د ۹۰ ورځو مجموعه ۳۰ ورځې هم لري.',
              ),
              style: Theme.of(context).textTheme.bodySmall,
            ),
          Text(
            medicineText(
              context,
              'Expired stock is not sellable. Keep it separate and process returns or write-offs in the authorized web workflow.',
              'دواهای منقضی قابل فروش نیستند؛ جدا نگهداری و برگشت یا حذف را از مسیر مجاز وب انجام دهید.',
              'منقضي درمل مه پلورئ؛ جلا یې وساتئ او بېرته سپارل یا حذف په مجاز وېب کې ترسره کړئ.',
            ),
            style: Theme.of(context).textTheme.bodySmall,
          ),
        ],
        if (expiry && MobileWriteOffQueue.permitted(widget.user))
          FutureBuilder<List<WriteOffRequestView>>(
            future: MobileWriteOffQueue(widget.db).requests(),
            builder: (context, snapshot) => Column(
              children: [
                for (final row in snapshot.data ?? <WriteOffRequestView>[])
                  ListTile(
                    title: Text('${row.batch} · ${row.quantity}'),
                    subtitle: Text(
                      '${row.state}${row.error == null ? "" : " · ${row.error}"}',
                    ),
                  ),
              ],
            ),
          ),
        if (data.rows.isEmpty)
          Text(expiry ? s.noExpiryMatches : s.noBatchMatches),
        for (final b in data.rows)
          DarmaltoonCard(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (b.band == InventoryExpiryBand.expired)
                  Text(
                    expiredLabel,
                    style: const TextStyle(
                      color: AppColors.danger,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                Text(
                  b.medicine,
                  style: const TextStyle(fontWeight: FontWeight.w800),
                ),
                Text(
                  '${s.batch}: ${b.number.isEmpty ? '—' : b.number} · ${s.location}: ${names[b.location] ?? b.location}',
                ),
                Text(
                  '${s.expires}: ${b.expiry == null ? '—' : MaterialLocalizations.of(context).formatShortDate(b.expiry!)}',
                ),
                Text('${b.quantity.compact} ${b.unit} · ${b.status}'),
                if (_canSeeCost) Text('AFN ${b.acquisitionValue.compact}'),
                if (MobileWriteOffQueue.permitted(widget.user) &&
                    b.band == InventoryExpiryBand.expired &&
                    b.quantity.isPositive &&
                    b.status != 'recalled')
                  TextButton(
                    onPressed: _queuingWriteoff
                        ? null
                        : () => _queueWriteoff(b),
                    child: Text(
                      medicineText(
                        context,
                        'Request write-off',
                        'درخواست حذف',
                        'د حذف غوښتنه',
                      ),
                    ),
                  ),
              ],
            ),
          ),
        _pager(context, data.total, data.hasNext),
      ],
    );
  }

  Widget _storage(
    BuildContext context,
    List<StorageSummary> locations,
    Map<String, String> names,
  ) {
    final s = ModuleStrings.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          medicineText(
            context,
            'Cached stock locations',
            'محلات ذخیره موجود',
            'ځايي زېرمتونونه',
          ),
        ),
        Text(
          medicineText(
            context,
            'Synced location names are shown when available; rack and shelf mapping remains pending.',
            'نام محل همگام‌شده نمایش داده می‌شود؛ رَک و الماری باقی مانده است.',
            'همغږي شوی د ځای نوم ښکاري؛ د المارۍ نقشه پاتې ده.',
          ),
        ),
        if (locations.isEmpty) Text(s.noBatchMatches),
        for (final loc in locations)
          DarmaltoonCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  names[loc.id] ?? loc.id,
                  style: const TextStyle(fontWeight: FontWeight.w800),
                ),
                Text(
                  '${s.tabBatches}: ${loc.batches} · ${s.expired}: ${loc.expired}',
                ),
                Text(
                  medicineText(
                    context,
                    'Non-active batches: ${loc.blocked}',
                    'بچ غیرفعال: ${loc.blocked}',
                    'غیرفعالې بستې: ${loc.blocked}',
                  ),
                ),
                TextButton(
                  onPressed: () => _change(() {
                    _tab = 1;
                    _location = loc.id;
                  }),
                  child: Text(s.tabBatches),
                ),
              ],
            ),
          ),
      ],
    );
  }

  Widget _movements(
    BuildContext context,
    List<StockSaleMovement> rows,
    Map<String, String> names,
  ) {
    final s = ModuleStrings.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          medicineText(
            context,
            'Latest 100 device-local POS deductions',
            'آخرین ۱۰۰ برداشت فروش همین دستگاه',
            'د دې وسیلې وروستي ۱۰۰ پلوري کمښتونه',
          ),
        ),
        Text(
          medicineText(
            context,
            'Server receipts, transfers and adjustments are not included in this local view.',
            'رسیدها، انتقالات و تعدیلات سرور در این نمایش محلی شامل نیستند.',
            'د سرور رسیدونه، لېږد او تعدیلات په دې ځايي لید کې نشته.',
          ),
        ),
        if (_canSeeCost && widget.user.supportsInventoryWriteOff)
          FutureBuilder<List<ServerStockMovement>>(
            future: MobileWriteOffQueue(widget.db).history(_location),
            builder: (context, snapshot) => Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  medicineText(
                    context,
                    "Server stock movements (cached; may overlap device sales)",
                    "حرکات ذخیره سرور (محلی؛ احتمال تکرار فروش دستگاه)",
                    "د سرور زېرمې حرکتونه (ځايي؛ پلور ښايي تکرار وي)",
                  ),
                ),
                for (final row in snapshot.data ?? <ServerStockMovement>[])
                  ListTile(
                    title: Text("${row.medicine} · ${row.batch}"),
                    subtitle: Text(
                      "${row.type} · ${row.delta} · ${row.occurredAt}",
                    ),
                    trailing: Text(row.balance),
                  ),
              ],
            ),
          ),
        if (rows.isEmpty)
          Text(
            medicineText(
              context,
              'No local sale movements',
              'حرکت فروش محلی موجود نیست',
              'ځايي پلوري خوځښت نشته',
            ),
          ),
        for (final row in rows)
          DarmaltoonCard(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  row.medicineName,
                  style: const TextStyle(fontWeight: FontWeight.w800),
                ),
                Text(
                  '${s.batch}: ${row.batchNumber} · ${names[row.locationId] ?? row.locationId}',
                ),
                Text(
                  '−${row.quantity} · ${MaterialLocalizations.of(context).formatShortDate(row.createdAt)}',
                ),
              ],
            ),
          ),
      ],
    );
  }
}
