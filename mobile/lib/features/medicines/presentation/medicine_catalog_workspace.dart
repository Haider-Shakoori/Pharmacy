import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_authorizer.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/core/widgets/medicine_barcode_scanner.dart';
import 'package:businessos_pharmacy/features/catalog/data/offline_catalog_browser.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_catalog_repository.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_duplicate_preflight.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_registration_catalog_refresh.dart';
import 'package:businessos_pharmacy/features/medicines/data/offline_catalog_request_queue.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_image_acquisition.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_handoff.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_coordinator.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_review.dart';
import 'package:businessos_pharmacy/features/medicines/domain/offline_medicine_text_parser.dart';
import 'package:businessos_pharmacy/features/medicines/domain/picker_medicine_image_source.dart';
import 'package:businessos_pharmacy/features/medicines/domain/platform_medicine_ocr.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_registration_dialog.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_scan_flow.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_scan_review_panel.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:drift/drift.dart' hide Column;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

class MedicineCatalogWorkspace extends ConsumerWidget {
  const MedicineCatalogWorkspace({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final s = ModuleStrings.of(context);
    return ref
        .watch(mobileRegistrationProvider)
        .when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (error, _) => Text(s.registerToViewStock),
          data: (user) {
            if (user == null) return Text(s.registerToViewStock);
            if (!user.permissions.any(
              (p) => [
                'pos.sell',
                'inventory.manage',
                'medicines.manage',
              ].contains(p),
            )) {
              return Text(s.stockNotPermitted);
            }
            return ref
                .watch(pharmacyDatabaseProvider)
                .when(
                  loading: () =>
                      const Center(child: CircularProgressIndicator()),
                  error: (error, _) => Text(s.noMedicinesMatch),
                  data: (db) => _CatalogBody(
                    key: ValueKey((db, user.userId)),
                    db: db,
                    user: user,
                  ),
                );
          },
        );
  }
}

class _CatalogBody extends ConsumerStatefulWidget {
  const _CatalogBody({required this.db, required this.user, super.key});
  final PharmacyDatabase db;
  final MobileRegistration user;

  @override
  ConsumerState<_CatalogBody> createState() => _CatalogBodyState();
}

class _CatalogBodyState extends ConsumerState<_CatalogBody> {
  final _search = TextEditingController();
  Timer? _debounce;
  MedicineFilter _filter = MedicineFilter.all;
  int _page = 0;
  late Future<MedicineCatalogPage> _future;
  late Future<List<CatalogRequestView>> _requests;

  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _requests = OfflineCatalogRequestQueue(widget.db).requests();
    _future = MedicineCatalogRepository(widget.db).load(
      search: _search.text,
      filter: _filter,
      page: _page,
      lowThreshold: widget.user.lowStockThreshold,
      nearExpiryDays: widget.user.nearExpiryDays,
    );
  }

  @override
  void dispose() {
    _debounce?.cancel();
    _search.dispose();
    super.dispose();
  }

  Future<void> _add(bool scan) async {
    final created = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) =>
            _MedicineAddPage(db: widget.db, user: widget.user, scan: scan),
      ),
    );
    if (mounted && created == true) {
      setState(() {
        _page = 0;
        _load();
      });
    }
  }

  Future<void> _barcodeSearch() async {
    final value = await Navigator.of(context).push<String>(
      MaterialPageRoute(builder: (_) => const MedicineBarcodeScanner()),
    );
    if (!mounted || value == null || value.isEmpty) return;
    _debounce?.cancel();
    setState(() {
      _search.text = value;
      _filter = MedicineFilter.all;
      _page = 0;
      _load();
    });
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    final a = AppStrings.of(context);
    final canAdd = widget.user.permissions.contains('medicines.manage');
    return FutureBuilder<MedicineCatalogPage>(
      future: _future,
      builder: (context, snapshot) {
        final data = snapshot.connectionState == ConnectionState.done
            ? snapshot.data
            : null;
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            if (canAdd)
              FutureBuilder<List<CatalogRequestView>>(
                future: _requests,
                builder: (context, snapshot) {
                  if (!snapshot.hasData) return const SizedBox.shrink();
                  return Column(
                    children: [
                      for (final request in snapshot.data!)
                        DarmaltoonCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Text('${request.brand} · ${request.code}'),
                              Text(switch (request.state) {
                                'accepted' => medicineText(
                                  context,
                                  'Accepted — waiting for catalog sync',
                                  'تأیید شد — در انتظار همگام‌سازی',
                                  'تایید شو — د همغږۍ په تمه',
                                ),
                                'rejected' => medicineText(
                                  context,
                                  'Rejected — resolve request',
                                  'رد شد — درخواست را بررسی کنید',
                                  'رد شو — غوښتنه حل کړئ',
                                ),
                                _ => medicineText(
                                  context,
                                  'Queued — not yet registered',
                                  'در صف — هنوز ثبت نشده',
                                  'په کتار کې — لا نه دی ثبت شوی',
                                ),
                              }),
                              if (request.error != null) Text(request.error!),
                            ],
                          ),
                        ),
                    ],
                  );
                },
              ),
            Row(
              children: [
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      if (data != null)
                        Text(
                          medicineText(
                            context,
                            '${data.total} in local catalog',
                            '${data.total} در فهرست محلی',
                            '${data.total} په ځايي لېست کې',
                          ),
                        ),
                      Text(
                        a.medicines,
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
                if (canAdd)
                  IconButton.filled(
                    tooltip: medicineText(
                      context,
                      'Add medicine',
                      'افزودن دوا',
                      'درمل زیاتول',
                    ),
                    onPressed: () => _add(false),
                    icon: const Icon(Icons.add),
                  ),
              ],
            ),
            const SizedBox(height: 12),
            TextField(
              controller: _search,
              decoration: InputDecoration(
                prefixIcon: const Icon(Icons.search),
                suffixIcon: IconButton(
                  tooltip: medicineText(
                    context,
                    'Scan barcode',
                    'اسکن بارکود',
                    'بارکوډ سکن کړئ',
                  ),
                  onPressed: _barcodeSearch,
                  icon: const Icon(Icons.qr_code_scanner),
                ),
                hintText: medicineText(
                  context,
                  'Search brand, generic, barcode',
                  'جستجوی نام تجارتی، جنریک یا بارکود',
                  'سوداګریز نوم، جنریک یا بارکوډ ولټوئ',
                ),
              ),
              onChanged: (_) {
                _debounce?.cancel();
                _debounce = Timer(const Duration(milliseconds: 250), () {
                  if (mounted) {
                    setState(() {
                      _page = 0;
                      _load();
                    });
                  }
                });
              },
              onSubmitted: (_) {
                _debounce?.cancel();
                setState(() {
                  _page = 0;
                  _load();
                });
              },
            ),
            const SizedBox(height: 8),
            Wrap(
              spacing: 8,
              runSpacing: 4,
              children: [
                for (final option in [
                  (
                    MedicineFilter.all,
                    medicineText(context, 'All', 'همه', 'ټول'),
                  ),
                  (
                    MedicineFilter.lowStock,
                    '${s.lowStock}${data == null ? '' : ' ${data.low}'}',
                  ),
                  (
                    MedicineFilter.expiring,
                    '${s.expiringSoon}${data == null ? '' : ' ${data.expiring}'}',
                  ),
                  (
                    MedicineFilter.noBarcode,
                    '${medicineText(context, 'No barcode', 'بدون بارکود', 'بې بارکوډ')}${data == null ? '' : ' ${data.noBarcode}'}',
                  ),
                ])
                  ChoiceChip(
                    label: Text(option.$2),
                    selected: _filter == option.$1,
                    onSelected: (_) => setState(() {
                      _filter = option.$1;
                      _page = 0;
                      _load();
                    }),
                  ),
              ],
            ),
            if (canAdd)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 8),
                child: FilledButton.icon(
                  onPressed: () => _add(true),
                  icon: const Icon(Icons.document_scanner_outlined),
                  label: Text(
                    medicineText(
                      context,
                      'Scan box to add',
                      'اسکن بسته برای افزودن',
                      'د زیاتولو لپاره بسته سکن کړئ',
                    ),
                  ),
                ),
              ),
            if (snapshot.connectionState != ConnectionState.done)
              const LinearProgressIndicator()
            else if (snapshot.hasError)
              Text(
                medicineText(
                  context,
                  'Unable to load catalog. Refresh to retry.',
                  'بارگیری فهرست ناکام شد؛ دوباره تلاش کنید.',
                  'لېست پورته نه شو؛ بیا هڅه وکړئ.',
                ),
              )
            else if (data != null) ...[
              if (data.items.isEmpty)
                Padding(
                  padding: const EdgeInsets.all(16),
                  child: Text(s.noMedicinesMatch),
                ),
              if (data.items.isNotEmpty)
                DarmaltoonCard(
                  padding: const EdgeInsets.all(8),
                  child: Column(
                    children: [
                      for (var i = 0; i < data.items.length; i++) ...[
                        if (i > 0) const Divider(),
                        _MedicineRow(
                          item: data.items[i],
                          onTap: () => Navigator.of(context).push<void>(
                            MaterialPageRoute(
                              builder: (_) =>
                                  _MedicineDetails(item: data.items[i]),
                            ),
                          ),
                        ),
                      ],
                    ],
                  ),
                ),
              Wrap(
                crossAxisAlignment: WrapCrossAlignment.center,
                alignment: WrapAlignment.center,
                children: [
                  IconButton(
                    tooltip: s.previousPage,
                    onPressed: _page == 0
                        ? null
                        : () => setState(() {
                            _page--;
                            _load();
                          }),
                    icon: const Icon(Icons.chevron_left),
                  ),
                  Text('${s.pageNumber(_page + 1)} · ${data.matching}'),
                  IconButton(
                    tooltip: s.nextPage,
                    onPressed: !data.hasNext
                        ? null
                        : () => setState(() {
                            _page++;
                            _load();
                          }),
                    icon: const Icon(Icons.chevron_right),
                  ),
                ],
              ),
            ],
          ],
        );
      },
    );
  }
}

class _MedicineRow extends StatelessWidget {
  const _MedicineRow({required this.item, required this.onTap});
  final CatalogMedicine item;
  final VoidCallback onTap;
  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    final low = item.low;
    final out = !item.available.isPositive;
    final min = item.minPrice;
    final max = item.maxPrice;
    final price = min == null
        ? '—'
        : 'AFN ${min.compact}${max != null && max.compareTo(min) != 0 ? '–${max.compact}' : ''}';
    return InkWell(
      onTap: onTap,
      borderRadius: BorderRadius.circular(12),
      child: Padding(
        padding: const EdgeInsets.all(8),
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            const CircleAvatar(
              backgroundColor: AppColors.primaryContainer,
              foregroundColor: AppColors.primary,
              child: Icon(Icons.medication_outlined),
            ),
            const SizedBox(width: 8),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    item.brand,
                    style: const TextStyle(fontWeight: FontWeight.w800),
                  ),
                  Text(
                    [
                      item.generic,
                      item.strength,
                      item.form,
                    ].where((v) => v.isNotEmpty).join(' · '),
                  ),
                  if (item.expiring)
                    Text(
                      s.expiringSoon,
                      style: const TextStyle(color: AppColors.warning),
                    ),
                  if (item.noBarcode)
                    Text(
                      medicineText(
                        context,
                        'No barcode',
                        'بدون بارکود',
                        'بې بارکوډ',
                      ),
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                  Wrap(
                    spacing: 8,
                    runSpacing: 4,
                    crossAxisAlignment: WrapCrossAlignment.center,
                    children: [
                      Text(
                        price,
                        style: const TextStyle(fontWeight: FontWeight.w700),
                      ),
                      Container(
                        padding: const EdgeInsets.symmetric(
                          horizontal: 8,
                          vertical: 4,
                        ),
                        decoration: BoxDecoration(
                          color:
                              (out
                                      ? AppColors.danger
                                      : low
                                      ? AppColors.warning
                                      : AppColors.success)
                                  .withValues(alpha: 0.12),
                          borderRadius: BorderRadius.circular(10),
                        ),
                        child: Text(
                          '${item.available.compact} ${item.unit}${out
                              ? ' · ${s.metricOutOfStock}'
                              : low
                              ? ' · ${s.lowStock}'
                              : ''}',
                          style: TextStyle(
                            color: out ? AppColors.danger : AppColors.navy,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                    ],
                  ),
                ],
              ),
            ),
            const Icon(Icons.chevron_right),
          ],
        ),
      ),
    );
  }
}

class _MedicineDetails extends StatelessWidget {
  const _MedicineDetails({required this.item});
  final CatalogMedicine item;
  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(item.brand)),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            DarmaltoonCard(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    item.brand,
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                  Text(
                    [
                      item.generic,
                      item.strength,
                      item.form,
                    ].where((v) => v.isNotEmpty).join(' · '),
                  ),
                  Text(
                    '${medicineText(context, 'Medicine code', 'کود دوا', 'د درملو کوډ')}: ${item.code.isEmpty ? '—' : item.code}',
                  ),
                  Text(
                    '${medicineText(context, 'Barcode', 'بارکود', 'بارکوډ')}: ${item.barcode.isEmpty ? '—' : item.barcode}',
                  ),
                  Text('${s.stock}: ${item.available.compact} ${item.unit}'),
                  Text(
                    medicineText(
                      context,
                      'Rack and shelf data are not supplied by the current mobile API.',
                      'معلومات رَک و الماری از API فعلی موبایل دریافت نمی‌شود.',
                      'د المارۍ معلومات د اوسني موبایل API له لارې نه راځي.',
                    ),
                  ),
                ],
              ),
            ),
            const SizedBox(height: 12),
            Text(s.tabBatches, style: Theme.of(context).textTheme.titleMedium),
            for (final batch in item.batches)
              Card(
                child: ListTile(
                  title: Text(batch.number.isEmpty ? '—' : batch.number),
                  subtitle: Text(
                    '${s.location}: ${batch.location}\n${s.expires}: ${batch.expiry == null ? '—' : MaterialLocalizations.of(context).formatShortDate(batch.expiry!)}\n${batch.status}',
                  ),
                  trailing: Text('${batch.quantity.compact} ${item.unit}'),
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class _MedicineAddPage extends ConsumerStatefulWidget {
  const _MedicineAddPage({
    required this.db,
    required this.user,
    required this.scan,
  });
  final PharmacyDatabase db;
  final MobileRegistration user;
  final bool scan;
  @override
  ConsumerState<_MedicineAddPage> createState() => _MedicineAddPageState();
}

class _MedicineAddPageState extends ConsumerState<_MedicineAddPage> {
  ReviewedMedicineScan? _reviewed;
  Future<List<String>>? _duplicates;
  bool _approved = false;
  bool _busy = false;
  String? _error;
  bool _created = false;
  late bool _scan = widget.scan;

  void _review(ReviewedMedicineScan reviewed) {
    setState(() {
      _reviewed = reviewed;
      _approved = false;
      _error = null;
      _duplicates = OfflineCatalogBrowser(widget.db)
          .possibleDuplicateMedicineNames(
            brandName: reviewed.brandName,
            barcode: reviewed.barcode,
            genericName: reviewed.genericName,
          );
    });
  }

  bool _stillAuthorized() {
    final current = ref.read(mobileRegistrationProvider).asData?.value;
    final db = ref.read(pharmacyDatabaseProvider).asData?.value;
    return current != null &&
        current.tenantId == widget.user.tenantId &&
        current.userId == widget.user.userId &&
        current.permissions.contains('medicines.manage') &&
        identical(db, widget.db);
  }

  Future<void> _register(List<String> matches, {bool copy = false}) async {
    if (_busy ||
        !_approved ||
        _reviewed == null ||
        matches.isNotEmpty ||
        !_stillAuthorized()) {
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final handoff = MedicineRegistrationHandoff.prepare(
        reviewed: _reviewed!,
        duplicateCheckCompleted: true,
        possibleDuplicates: matches,
      );
      final current = ref.read(mobileRegistrationProvider).asData!.value!;
      if (copy) {
        final client = http.Client();
        try {
          final serverMatches = await MedicineDuplicatePreflight(
            environment: AppEnvironment.current,
            client: client,
          ).check(registration: current, handoff: handoff);
          if (serverMatches.isNotEmpty) {
            throw StateError(
              'Potential duplicate medicines: ${serverMatches.join(', ')}',
            );
          }
        } finally {
          client.close();
        }
        if (!mounted || !_stillAuthorized()) return;
        await Clipboard.setData(
          ClipboardData(
            text: [
              'Brand: ${handoff.brandName}',
              if (handoff.genericName != null)
                'Generic: ${handoff.genericName}',
              if (handoff.strength != null) 'Strength: ${handoff.strength}',
              if (handoff.dosageForm != null) 'Form: ${handoff.dosageForm}',
              if (handoff.barcode != null) 'Barcode: ${handoff.barcode}',
            ].join('\n'),
          ),
        );
        if (mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(content: Text(ModuleStrings.of(context).handoffCopied)),
          );
        }
        return;
      }
      final registrationRepository = ref.read(
        mobileRegistrationRepositoryProvider,
      );
      final secure = ref.read(secureStoreProvider);
      final id = await showDialog<String>(
        context: context,
        barrierDismissible: false,
        builder: (_) => MedicineRegistrationDialog(
          handoff: handoff,
          registration: current,
          queueOffline: current.supportsCatalogRequests
              ? (form) => OfflineCatalogRequestQueue(widget.db).enqueue(
                  user: current,
                  form: form,
                  authorize: () async {
                    final latest = await registrationRepository.load();
                    if (latest == null ||
                        latest.tenantId != current.tenantId ||
                        latest.userId != current.userId ||
                        latest.activationId != current.activationId ||
                        !latest.supportsCatalogRequests ||
                        !latest.permissions.contains('medicines.manage')) {
                      throw StateError('Registration or permissions changed.');
                    }
                    await OfflineLeaseAuthorizer(
                      database: widget.db,
                      registrationRepository: registrationRepository,
                      secureStore: secure,
                    ).assertCanTransact();
                  },
                )
              : null,
        ),
      );
      if (!mounted || id == null) return;
      if (id.startsWith('queued:')) {
        Navigator.pop(context, true);
        return;
      }
      // Server already committed: do not offer a retry of registration.
      setState(() {
        _created = true;
        _reviewed = null;
        _duplicates = null;
      });
      try {
        await refreshRegisteredMedicineCatalog(ref);
        if (!mounted) return;
        final rows = await widget.db
            .customSelect(
              'SELECT id FROM local_medicines WHERE id = ? AND is_deleted = 0',
              variables: [Variable<String>(id)],
            )
            .get();
        if (rows.isEmpty) {
          throw StateError(
            'Medicine created but not yet present in the local catalog.',
          );
        }
        if (mounted) Navigator.pop(context, true);
      } catch (error) {
        reportAppFailure(FailureArea.medicines, error);
        if (mounted) {
          setState(
            () => _error = failureMessage(context, classifyFailure(error)),
          );
        }
      }
    } catch (error) {
      reportAppFailure(FailureArea.medicines, error);
      if (mounted) {
        setState(
          () => _error = failureMessage(context, classifyFailure(error)),
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final s = ModuleStrings.of(context);
    return Scaffold(
      appBar: AppBar(
        title: Text(
          medicineText(context, 'Add medicine', 'افزودن دوا', 'درمل زیاتول'),
        ),
      ),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (!_created && _reviewed == null) ...[
              Text(
                medicineText(
                  context,
                  'OCR and review work offline. Registration can be queued if supported; the medicine is usable only after server confirmation.',
                  'اسکن و بررسی آفلاین است؛ درخواست ثبت در صورت پشتیبانی در صف قرار می‌گیرد و پس از تأیید سرور قابل استفاده است.',
                  'سکن او کتنه افلاین ده؛ که ملاتړ وي غوښتنه کتار ته ځي او له تایید وروسته کارېږي.',
                ),
              ),
              Wrap(
                spacing: 8,
                children: [
                  ChoiceChip(
                    label: Text(
                      medicineText(context, 'Manual', 'دستی', 'لاسي'),
                    ),
                    selected: !_scan,
                    onSelected: (_) => setState(() => _scan = false),
                  ),
                  ChoiceChip(
                    label: Text(s.scanLabel),
                    selected: _scan,
                    onSelected: (_) => setState(() => _scan = true),
                  ),
                ],
              ),
              if (_scan)
                MedicineScanFlow(
                  images: MedicineImageAcquisition(PickerMedicineImageSource()),
                  scanner: const MedicineScanCoordinator(
                    ocr: PlatformMedicineOcr(),
                  ),
                  onConfirmed: _review,
                )
              else
                MedicineScanReviewPanel(
                  draft: const MedicineScanDraft(sourceText: ''),
                  onConfirmed: _review,
                ),
            ],
            if (_reviewed != null)
              DarmaltoonCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      _reviewed!.brandName,
                      style: Theme.of(context).textTheme.titleLarge,
                    ),
                    Text(
                      [
                        _reviewed!.genericName,
                        _reviewed!.strength,
                        _reviewed!.dosageForm,
                        _reviewed!.barcode,
                      ].whereType<String>().join(' · '),
                    ),
                    FutureBuilder<List<String>>(
                      future: _duplicates,
                      builder: (context, snapshot) {
                        if (snapshot.connectionState != ConnectionState.done) {
                          return Text(s.checkingDuplicates);
                        }
                        if (snapshot.hasError || !snapshot.hasData) {
                          return Text(s.duplicateUnavailable);
                        }
                        final matches = snapshot.data!;
                        return Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Text(
                              matches.isEmpty
                                  ? s.noLocalMatches
                                  : s.possibleDuplicatesCount(matches.length),
                            ),
                            if (matches.isNotEmpty) Text(matches.join(', ')),
                            CheckboxListTile(
                              value: _approved,
                              onChanged: _busy || matches.isNotEmpty
                                  ? null
                                  : (v) =>
                                        setState(() => _approved = v ?? false),
                              title: Text(s.approveHandoff),
                              subtitle: Text(s.approveHandoffBody),
                            ),
                            FilledButton(
                              onPressed:
                                  _busy || !_approved || matches.isNotEmpty
                                  ? null
                                  : () => _register(matches),
                              child: Text(s.registerReviewed),
                            ),
                            OutlinedButton(
                              onPressed:
                                  _busy || !_approved || matches.isNotEmpty
                                  ? null
                                  : () => _register(matches, copy: true),
                              child: Text(s.prepareHandoff),
                            ),
                          ],
                        );
                      },
                    ),
                    TextButton(
                      onPressed: _busy
                          ? null
                          : () => setState(() {
                              _reviewed = null;
                              _duplicates = null;
                              _approved = false;
                            }),
                      child: Text(
                        medicineText(
                          context,
                          'Start again',
                          'آغاز دوباره',
                          'بیا پیل کړئ',
                        ),
                      ),
                    ),
                  ],
                ),
              ),
            if (_busy) const LinearProgressIndicator(),
            if (_error != null)
              Text(
                _error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            if (_created)
              FilledButton(
                onPressed: _busy ? null : () => Navigator.pop(context, true),
                child: Text(
                  medicineText(
                    context,
                    'Return to catalog',
                    'بازگشت به فهرست',
                    'لېست ته ستنېدل',
                  ),
                ),
              ),
          ],
        ),
      ),
    );
  }
}
