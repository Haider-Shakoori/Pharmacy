import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_authorizer.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/catalog/presentation/stock_workspace.dart';
import 'package:businessos_pharmacy/features/finance/presentation/finance_workspace.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_catalog_workspace.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/pos/presentation/offline_pos_panel.dart';
import 'package:businessos_pharmacy/features/reports/data/offline_sales_summary.dart';
import 'package:businessos_pharmacy/features/reports/presentation/reports_workspace.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_csv_files.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_ledger.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_operations.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_activation_page.dart';
import 'package:drift/drift.dart' hide Column;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class StandaloneShell extends ConsumerStatefulWidget {
  const StandaloneShell({
    required this.user,
    required this.localeNotifier,
    required this.onLock,
    super.key,
  });
  final MobileRegistration user;
  final ValueNotifier<AppLocale> localeNotifier;
  final VoidCallback onLock;
  @override
  ConsumerState<StandaloneShell> createState() => _StandaloneShellState();
}

class _StandaloneShellState extends ConsumerState<StandaloneShell> {
  int index = 0, revision = 0;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  @override
  Widget build(BuildContext context) {
    final s = AppStrings.of(context);
    return Scaffold(
      appBar: AppBar(
        title: const Row(
          children: [
            DarmaltoonBrandMark(),
            SizedBox(width: 8),
            Flexible(child: Text('Darmaltoon')),
          ],
        ),
        actions: [
          IconButton(
            tooltip: failureText(
              context,
              'Diagnostics',
              'عیب‌یابی',
              'ستونزې موندنه',
            ),
            onPressed: () => Navigator.of(context).push<void>(
              MaterialPageRoute(builder: (_) => const AppDiagnosticsView()),
            ),
            icon: const Icon(Icons.bug_report_outlined),
          ),
          PopupMenuButton<AppLocale>(
            icon: const Icon(Icons.language),
            onSelected: (locale) => widget.localeNotifier.value = locale,
            itemBuilder: (_) => [
              for (final locale in AppLocale.values)
                PopupMenuItem(value: locale, child: Text(locale.label)),
            ],
          ),
          IconButton(
            tooltip: t('Lock', 'قفل', 'قلف'),
            onPressed: widget.onLock,
            icon: const Icon(Icons.lock_outline),
          ),
        ],
      ),
      body: SafeArea(
        child: index == 1
            ? const Padding(
                padding: EdgeInsets.all(8),
                child: OfflinePosPanel(),
              )
            : ref
                  .watch(pharmacyDatabaseProvider)
                  .when(
                    loading: () =>
                        const Center(child: CircularProgressIndicator()),
                    error: (e, _) => Center(child: Text(e.toString())),
                    data: (db) => ListView(
                      padding: const EdgeInsets.all(16),
                      children: [
                        DarmaltoonStatus(
                          label: t(
                            'Standalone • data stays on this device',
                            'مستقل • معلومات در همین دستگاه',
                            'خپلواک • معلومات په همدې وسیله',
                          ),
                          icon: Icons.phonelink_lock,
                          tone: DarmaltoonStatusTone.neutral,
                        ),
                        if (widget.user.leaseExpired)
                          Text(
                            t(
                              'Read only — renew license',
                              'فقط خواندن — تمدید جواز',
                              'یوازې لوستل — جواز نوی کړئ',
                            ),
                          ),
                        const SizedBox(height: 12),
                        if (index == 0) ...[
                          Text(
                            widget.user.tenantName,
                            style: Theme.of(context).textTheme.headlineSmall,
                          ),
                          FutureBuilder<OfflineSalesSummary>(
                            future: OfflineSalesSummaryRepository(db)
                                .forBusinessDate(
                                  StandaloneLedger.date(DateTime.now()),
                                ),
                            builder: (context, snapshot) => DarmaltoonCard(
                              child: Text(
                                snapshot.hasData
                                    ? '${t("Today’s sales", "فروش امروز", "د نن پلور")}: AFN ${snapshot.data!.total.compact} · ${snapshot.data!.salesCount}'
                                    : t(
                                        'Today’s sales unavailable',
                                        'فروش امروز در دسترس نیست',
                                        'د نن پلور نشته',
                                      ),
                              ),
                            ),
                          ),
                          const SizedBox(height: 12),
                          FilledButton.icon(
                            onPressed: () => setState(() => index = 1),
                            icon: const Icon(Icons.point_of_sale),
                            label: Text(s.pos),
                          ),
                          OutlinedButton.icon(
                            onPressed: () => setState(() => index = 4),
                            icon: const Icon(Icons.inventory_2_outlined),
                            label: Text(
                              t(
                                'Manage local operations',
                                'مدیریت عملیات محلی',
                                'ځايي کارونه اداره کړئ',
                              ),
                            ),
                          ),
                        ],
                        if (index == 2) ...[
                          _OperationsPanel(
                            db: db,
                            user: widget.user,
                            section: 'medicine',
                            onChanged: () => setState(() => revision++),
                          ),
                          MedicineCatalogWorkspace(key: ValueKey(revision)),
                        ],
                        if (index == 3) const ReportsWorkspace(),
                        if (index == 4) ...[
                          _OperationsPanel(
                            db: db,
                            user: widget.user,
                            section: 'all',
                            onChanged: () => setState(() => revision++),
                          ),
                          const SizedBox(height: 12),
                          OutlinedButton.icon(
                            onPressed: () => _show(
                              t('Stock', 'موجودی', 'زېرمه'),
                              const StockWorkspace(),
                            ),
                            icon: const Icon(Icons.inventory),
                            label: Text(
                              t(
                                'Inventory and movements',
                                'موجودی و حرکات',
                                'زېرمه او حرکتونه',
                              ),
                            ),
                          ),
                          OutlinedButton.icon(
                            onPressed: () => _show(
                              t('Customers', 'مشتریان', 'پېرودونکي'),
                              const FinanceWorkspace(
                                section: FinanceSection.customers,
                              ),
                            ),
                            icon: const Icon(Icons.people_outline),
                            label: Text(
                              t(
                                'Customer balances',
                                'بیلانس مشتریان',
                                'د پېرودونکو پاتې پور',
                              ),
                            ),
                          ),
                          OutlinedButton.icon(
                            onPressed: () => _show(
                              t('Suppliers', 'تامین‌کنندگان', 'عرضه کوونکي'),
                              const FinanceWorkspace(
                                section: FinanceSection.suppliers,
                              ),
                            ),
                            icon: const Icon(Icons.local_shipping_outlined),
                            label: Text(
                              t(
                                'Supplier balances',
                                'بیلانس تامین‌کنندگان',
                                'د عرضه کوونکو پاتې پور',
                              ),
                            ),
                          ),
                          OutlinedButton.icon(
                            onPressed: () => _show(
                              t('Local journal', 'دفتر محلی', 'ځايي دفتر'),
                              _JournalView(db: db),
                            ),
                            icon: const Icon(Icons.receipt_long),
                            label: Text(
                              t(
                                'Local accounting journal',
                                'دفتر حسابداری محلی',
                                'ځايي حسابداري دفتر',
                              ),
                            ),
                          ),
                          OutlinedButton.icon(
                            onPressed: () => Navigator.of(context).push(
                              MaterialPageRoute<void>(
                                builder: (_) => StandaloneActivationPage(
                                  renewing: widget.user,
                                ),
                              ),
                            ),
                            icon: const Icon(Icons.verified_user_outlined),
                            label: Text(
                              t(
                                'Renew offline license',
                                'تمدید جواز آفلاین',
                                'افلاین جواز نوی کړئ',
                              ),
                            ),
                          ),
                          Text(
                            '${t("License valid until", "اعتبار جواز تا", "جواز اعتبار تر")}: ${MaterialLocalizations.of(context).formatShortDate(widget.user.leaseExpiresAt.toLocal())}',
                          ),
                        ],
                      ],
                    ),
                  ),
      ),
      bottomNavigationBar: NavigationBar(
        selectedIndex: index,
        onDestinationSelected: (v) => setState(() => index = v),
        destinations: [
          NavigationDestination(
            icon: const Icon(Icons.home_outlined),
            label: s.home,
          ),
          NavigationDestination(
            icon: const Icon(Icons.point_of_sale),
            label: s.pos,
          ),
          NavigationDestination(
            icon: const Icon(Icons.medication_outlined),
            label: s.medicines,
          ),
          NavigationDestination(
            icon: const Icon(Icons.bar_chart),
            label: s.reports,
          ),
          NavigationDestination(icon: const Icon(Icons.menu), label: s.more),
        ],
      ),
    );
  }

  void _show(String title, Widget child) => Navigator.of(context).push(
    MaterialPageRoute<void>(
      builder: (_) => Scaffold(
        appBar: AppBar(title: Text(title)),
        body: SafeArea(
          child: ListView(padding: const EdgeInsets.all(16), children: [child]),
        ),
      ),
    ),
  );
}

class _Field {
  const _Field(
    this.key,
    this.label, {
    this.initial = '',
    this.options,
    this.numeric = false,
    this.optional = false,
  });
  final String key, label, initial;
  final Map<String, String>? options;
  final bool numeric, optional;
}

class _OperationsPanel extends ConsumerStatefulWidget {
  const _OperationsPanel({
    required this.db,
    required this.user,
    required this.section,
    required this.onChanged,
  });
  final PharmacyDatabase db;
  final MobileRegistration user;
  final String section;
  final VoidCallback onChanged;
  @override
  ConsumerState<_OperationsPanel> createState() => _OperationsPanelState();
}

class _OperationsPanelState extends ConsumerState<_OperationsPanel> {
  bool busy = false;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  bool permitted(List<String> p) => p.every(widget.user.permissions.contains);
  _Field text(
    String key,
    String label, {
    String initial = '',
    bool optional = false,
    bool numeric = false,
  }) => _Field(
    key,
    label,
    initial: initial,
    optional: optional,
    numeric: numeric,
  );
  _Field pick(String key, String label, Map<String, String> choices) =>
      _Field(key, label, options: choices);
  Future<Map<String, String>> choices(String sql) async {
    final rows = await widget.db.customSelect(sql).get();
    return {
      for (final row in rows) row.read<String>('id'): row.read<String>('label'),
    };
  }

  Future<Map<String, String>> locations() => choices(
    "SELECT id,name AS label FROM local_stock_locations WHERE is_active=1 AND is_deleted=0 ORDER BY name",
  );
  Future<Map<String, String>> medicines() => choices(
    "SELECT id,brand_name||' · '||COALESCE(medicine_code,'') AS label FROM local_medicines WHERE is_active=1 AND is_deleted=0 ORDER BY brand_name",
  );
  Future<Map<String, String>> suppliers() => choices(
    "SELECT id,name AS label FROM local_suppliers WHERE is_active=1 AND is_deleted=0 ORDER BY name",
  );
  Future<Map<String, String>> batches() async {
    final rows = await widget.db
        .customSelect(
          "SELECT b.id,m.brand_name||' · '||b.batch_number||' · '||COALESCE(l.name,b.stock_location_id)||' ('||b.available_quantity||')' AS label,b.available_quantity FROM local_inventory_batches b JOIN local_medicines m ON m.id=b.medicine_id LEFT JOIN local_stock_locations l ON l.id=b.stock_location_id WHERE b.is_deleted=0 AND b.status<>'recalled' ORDER BY m.brand_name",
        )
        .get();
    return {
      for (final r in rows)
        if (FixedDecimal.parse(r.read<String>('available_quantity')).isPositive)
          r.read<String>('id'): r.read<String>('label'),
    };
  }

  Future<Map<String, String>> invoices(bool supplier) async {
    final table = supplier ? 'local_finance_invoices' : 'local_finance_sales';
    final rows = await widget.db
        .customSelect(
          "SELECT id,number||' · AFN '||due AS label,due FROM $table WHERE is_deleted=0 AND status NOT IN ('cancelled','draft') ORDER BY number",
        )
        .get();
    return {
      for (final row in rows)
        if (FixedDecimal.parse(row.read<String>('due')).isPositive)
          row.read<String>('id'): row.read<String>('label'),
    };
  }

  Future<StandaloneOperations> _ops() async {
    final repo = ref.read(mobileRegistrationRepositoryProvider);
    final current = await repo.load();
    if (current == null ||
        !current.standalone ||
        current.leaseToken != widget.user.leaseToken) {
      throw StateError('Standalone registration changed.');
    }
    final authorizer = OfflineLeaseAuthorizer(
      database: widget.db,
      registrationRepository: repo,
      secureStore: ref.read(secureStoreProvider),
    );
    return StandaloneOperations(
      widget.db,
      current,
      authorize: authorizer.assertCanTransact,
    );
  }

  Future<void> _run(
    String title,
    Future<List<_Field>> Function() prepare,
    Future<void> Function(StandaloneOperations, Map<String, String>) submit,
  ) async {
    if (busy || widget.user.leaseExpired) return;
    setState(() => busy = true);
    try {
      final fields = await prepare();
      if (fields.any((f) => f.options != null && f.options!.isEmpty)) {
        throw StateError(
          'Required records are missing. Create the prerequisite records first.',
        );
      }
      if (!mounted) return;
      final values = {for (final f in fields) f.key: f.initial};
      final form = GlobalKey<FormState>();
      var csvRevision = 0;
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (dialog) => StatefulBuilder(
          builder: (dialog, updateDialog) => AlertDialog(
            title: Text(title),
            content: SingleChildScrollView(
              child: Form(
                key: form,
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    for (final f in fields)
                      Padding(
                        padding: const EdgeInsets.only(bottom: 12),
                        child: f.options == null
                            ? TextFormField(
                                key: f.key == 'csv'
                                    ? ValueKey(csvRevision)
                                    : null,
                                initialValue: f.key == 'csv'
                                    ? values[f.key]
                                    : f.initial,
                                minLines: f.key == 'csv' ? 5 : 1,
                                maxLines: f.key == 'csv' ? 10 : 1,
                                keyboardType: f.key == 'csv'
                                    ? TextInputType.multiline
                                    : f.numeric
                                    ? const TextInputType.numberWithOptions(
                                        decimal: true,
                                      )
                                    : TextInputType.text,
                                decoration: InputDecoration(
                                  labelText: f.label,
                                  suffixIcon: f.key != 'csv'
                                      ? null
                                      : IconButton(
                                          tooltip: t(
                                            'Choose CSV file',
                                            'انتخاب فایل CSV',
                                            'د CSV فایل وټاکئ',
                                          ),
                                          icon: const Icon(Icons.folder_open),
                                          onPressed: () async {
                                            try {
                                              final data =
                                                  await StandaloneCsvFiles.pick();
                                              if (data != null &&
                                                  dialog.mounted) {
                                                updateDialog(() {
                                                  values[f.key] = data;
                                                  csvRevision++;
                                                });
                                              }
                                            } catch (e) {
                                              reportAppFailure(
                                                FailureArea.finance,
                                                e,
                                              );
                                              if (dialog.mounted) {
                                                ScaffoldMessenger.of(dialog)
                                                    .showSnackBar(
                                                      SnackBar(
                                                        content: Text(
                                                          failureMessage(
                                                            dialog,
                                                            classifyFailure(e),
                                                          ),
                                                        ),
                                                      ),
                                                    );
                                              }
                                            }
                                          },
                                        ),
                                ),
                                onChanged: (v) => values[f.key] = v,
                                validator: (v) =>
                                    !f.optional &&
                                        (v == null || v.trim().isEmpty)
                                    ? t('Required', 'ضروری', 'اړین')
                                    : null,
                              )
                            : DropdownButtonFormField<String>(
                                isExpanded: true,
                                decoration: InputDecoration(labelText: f.label),
                                items: [
                                  for (final entry in f.options!.entries)
                                    DropdownMenuItem(
                                      value: entry.key,
                                      child: Text(
                                        entry.value,
                                        maxLines: 1,
                                        overflow: TextOverflow.ellipsis,
                                      ),
                                    ),
                                ],
                                onChanged: (v) => values[f.key] = v ?? '',
                                validator: (v) => v == null
                                    ? t('Required', 'ضروری', 'اړین')
                                    : null,
                              ),
                      ),
                  ],
                ),
              ),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialog, false),
                child: Text(MaterialLocalizations.of(dialog).cancelButtonLabel),
              ),
              FilledButton(
                onPressed: () {
                  if (form.currentState!.validate()) {
                    Navigator.pop(dialog, true);
                  }
                },
                child: Text(t('Post locally', 'ثبت محلی', 'ځايي ثبت')),
              ),
            ],
          ),
        ),
      );
      if (confirmed != true || !mounted) return;
      final ops = await _ops();
      if (!mounted) return;
      await submit(ops, values);
      if (mounted) {
        widget.onChanged();
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(t('Posted locally', 'ثبت محلی شد', 'ځايي ثبت شو')),
          ),
        );
      }
    } catch (e) {
      reportAppFailure(FailureArea.finance, e);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(content: Text(failureMessage(context, classifyFailure(e)))),
        );
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Widget action(
    String label,
    IconData icon,
    List<String> p,
    Future<List<_Field>> Function() prepare,
    Future<void> Function(StandaloneOperations, Map<String, String>) submit,
  ) => permitted(p)
      ? OutlinedButton.icon(
          onPressed: busy || widget.user.leaseExpired
              ? null
              : () => _run(label, prepare, submit),
          icon: Icon(icon),
          label: Text(label),
        )
      : const SizedBox.shrink();
  _Field get quantity =>
      text('quantity', t('Quantity', 'مقدار', 'اندازه'), numeric: true);
  _Field get reason =>
      text('reason', t('Reason / note', 'دلیل / یادداشت', 'دلیل / یادښت'));
  _Field get method =>
      pick('method', t('Payment method', 'روش پرداخت', 'د تادیې ډول'), {
        'cash': t('Cash', 'نقد', 'نغدې'),
        'bank': t('Bank', 'بانک', 'بانک'),
        'mobile': t('Mobile', 'موبایل', 'موبایل'),
      });
  @override
  Widget build(BuildContext context) => DarmaltoonCard(
    child: Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          t('Local operations', 'عملیات محلی', 'ځايي کارونه'),
          style: Theme.of(context).textTheme.titleMedium,
        ),
        if (busy) const LinearProgressIndicator(),
        action(
          t('Add medicine', 'ثبت دوا', 'درمل ثبت کړئ'),
          Icons.medication_outlined,
          ['inventory.manage'],
          () async => [
            text('code', t('Medicine code', 'کد دوا', 'د درملو کوډ')),
            text('brand', t('Brand name', 'نام تجارتی', 'سوداګریز نوم')),
            text(
              'generic',
              t('Generic name', 'نام جنریک', 'عمومي نوم'),
              optional: true,
            ),
            text('strength', t('Strength', 'قوت', 'قوت'), optional: true),
            text('barcode', t('Barcode', 'بارکد', 'بارکوډ'), optional: true),
            text(
              'unit',
              t('Sale unit', 'واحد فروش', 'د پلور واحد'),
              initial: 'unit',
            ),
          ],
          (o, v) async {
            await o.addMedicine(
              code: v['code']!,
              brand: v['brand']!,
              unit: v['unit']!,
              generic: v['generic']!,
              barcode: v['barcode']!,
              strength: v['strength']!,
            );
          },
        ),
        if (widget.section == 'all') ...[
          action(
            t(
              'Walk-in invoice adjustment',
              'تعدیل مبلغ بل نقدی',
              'د نغدي بل سمون',
            ),
            Icons.tune,
            ['settings.manage'],
            () async => [
              pick(
                'enabled',
                t('Allow adjustment', 'اجازه تعدیل', 'سمون اجازه کړئ'),
                {
                  'false': t('Disabled', 'غیرفعال', 'غیرفعال'),
                  'true': t('Enabled', 'فعال', 'فعال'),
                },
              ),
            ],
            (o, v) => o.setWalkInAdjustmentEnabled(v['enabled'] == 'true'),
          ),
          action(
            t('Add stock location', 'ثبت محل موجودی', 'د زېرمې ځای ثبت کړئ'),
            Icons.store,
            ['inventory.manage'],
            () async => [
              text('code', t('Code', 'کد', 'کوډ')),
              text('name', t('Name', 'نام', 'نوم')),
            ],
            (o, v) async {
              await o.addLocation(v['code']!, v['name']!);
            },
          ),
          action(
            t('Add supplier', 'ثبت تامین‌کننده', 'عرضه کوونکی ثبت کړئ'),
            Icons.local_shipping_outlined,
            ['purchases.manage'],
            () async => [
              text('code', t('Code', 'کد', 'کوډ')),
              text('name', t('Name', 'نام', 'نوم')),
              text('phone', t('Phone', 'تلفن', 'تلیفون'), optional: true),
            ],
            (o, v) async {
              await o.addSupplier(v['code']!, v['name']!, v['phone']!);
            },
          ),
          action(
            t('Add customer', 'ثبت مشتری', 'پېرودونکی ثبت کړئ'),
            Icons.person_add_alt,
            ['customers.manage'],
            () async => [
              text('name', t('Name', 'نام', 'نوم')),
              text('phone', t('Phone', 'تلفن', 'تلیفون'), optional: true),
              text(
                'limit',
                t('Credit limit (AFN)', 'سقف اعتبار (AFN)', 'د پور حد (AFN)'),
                initial: '0',
                numeric: true,
              ),
            ],
            (o, v) async {
              await o.addCustomer(v['name']!, v['phone']!, v['limit']!);
            },
          ),
          action(
            t(
              'Receive batch / supplier invoice',
              'دریافت بچ / بل تامین‌کننده',
              'بسته ترلاسه / د عرضه کوونکي بل',
            ),
            Icons.add_box_outlined,
            ['purchases.manage', 'inventory.manage', 'accounting.manage'],
            () async => [
              pick('medicine', t('Medicine', 'دوا', 'درمل'), await medicines()),
              pick(
                'supplier',
                t('Supplier', 'تامین‌کننده', 'عرضه کوونکی'),
                await suppliers(),
              ),
              pick('location', t('Location', 'محل', 'ځای'), await locations()),
              text('number', t('Invoice number', 'شماره بل', 'د بل شمېره')),
              text(
                'lot',
                t(
                  'Batch number (optional)',
                  'شماره بچ (اختیاری)',
                  'د بستې شمېره (اختیاري)',
                ),
                optional: true,
              ),
              quantity,
              text(
                'cost',
                t(
                  'Unit cost (AFN)',
                  'قیمت خرید واحد (AFN)',
                  'د واحد پېر بیه (AFN)',
                ),
                numeric: true,
              ),
              text(
                'price',
                t(
                  'Unit sale price (AFN)',
                  'قیمت فروش واحد (AFN)',
                  'د واحد پلور بیه (AFN)',
                ),
                numeric: true,
              ),
              text(
                'expiry',
                t('Expiry YYYY-MM-DD', 'انقضا YYYY-MM-DD', 'ختم YYYY-MM-DD'),
              ),
            ],
            (o, v) async {
              await o.receive(
                medicine: v['medicine']!,
                supplier: v['supplier']!,
                location: v['location']!,
                number: v['number']!,
                lot: v['lot'] ?? '',
                quantity: v['quantity']!,
                cost: v['cost']!,
                price: v['price']!,
                expiry: v['expiry']!,
              );
            },
          ),
          for (final supplier in [false, true])
            action(
              supplier
                  ? t(
                      'Pay supplier invoice',
                      'پرداخت بل تامین‌کننده',
                      'د عرضه کوونکي بل تادیه',
                    )
                  : t(
                      'Receive customer payment',
                      'دریافت پرداخت مشتری',
                      'د پېرودونکي تادیه ترلاسه کړئ',
                    ),
              Icons.payments_outlined,
              [
                'accounting.manage',
                supplier ? 'purchases.pay' : 'customers.manage',
              ],
              () async => [
                pick(
                  'invoice',
                  t('Outstanding invoice', 'بل باقی‌مانده', 'پاتې بل'),
                  await invoices(supplier),
                ),
                pick(
                  'location',
                  t('Cash / account location', 'محل حساب', 'د حساب ځای'),
                  await locations(),
                ),
                method,
                text(
                  'value',
                  t('Amount (AFN)', 'مبلغ (AFN)', 'مبلغ (AFN)'),
                  numeric: true,
                ),
              ],
              (o, v) async {
                await o.pay(
                  supplier: supplier,
                  invoice: v['invoice']!,
                  location: v['location']!,
                  method: v['method']!,
                  value: v['value']!,
                );
              },
            ),
          action(
            t(
              'Reverse recorded payment',
              'برگشت پرداخت ثبت‌شده',
              'ثبت شوې تادیه بېرته واړوئ',
            ),
            Icons.undo,
            ['accounting.manage'],
            () async => [
              pick(
                'payment',
                t('Payment', 'پرداخت', 'تادیه'),
                await choices(
                  "SELECT id,kind||' · AFN '||amount||' · '||substr(id,1,8) AS label FROM local_standalone_payment_details WHERE reversed=0",
                ),
              ),
              reason,
            ],
            (o, v) async {
              await o.reverse(v['payment']!, v['reason']!);
            },
          ),
          action(
            t('Transfer stock', 'انتقال موجودی', 'زېرمه ولېږدئ'),
            Icons.swap_horiz,
            ['inventory.manage', 'inventory.adjust'],
            () async => [
              pick(
                'batch',
                t('Source batch', 'بچ مبدا', 'سرچینه بسته'),
                await batches(),
              ),
              pick('dest', t('Destination', 'مقصد', 'موخه'), await locations()),
              quantity,
              reason,
            ],
            (o, v) async {
              await o.transfer(
                v['batch']!,
                v['dest']!,
                v['quantity']!,
                v['reason']!,
              );
            },
          ),
          action(
            t('Import medicine CSV', 'وارد کردن CSV دوا', 'د درملو CSV واردول'),
            Icons.file_upload_outlined,
            ['inventory.manage'],
            () async => [
              text(
                'csv',
                t(
                  'Paste CSV content',
                  'متن CSV را وارد کنید',
                  'د CSV متن دننه کړئ',
                ),
              ),
            ],
            (o, v) async {
              await o.importMedicineCsv(v['csv']!);
            },
          ),
          action(
            t(
              'Import opening stock CSV',
              'وارد کردن موجودی افتتاحیه CSV',
              'د پیل زېرمتون CSV واردول',
            ),
            Icons.inventory_2_outlined,
            ['inventory.manage', 'accounting.manage'],
            () async => [
              pick(
                'location',
                t('Stock location', 'محل موجودی', 'د زېرمتون ځای'),
                await locations(),
              ),
              text(
                'csv',
                t(
                  'Paste CSV content',
                  'متن CSV را وارد کنید',
                  'د CSV متن دننه کړئ',
                ),
              ),
            ],
            (o, v) async {
              await o.importInventoryCsv(v['csv']!, v['location']!);
            },
          ),
          action(
            t(
              'Save CSV template file',
              'ذخیره فایل قالب CSV',
              'د CSV نمونه فایل خوندي کړئ',
            ),
            Icons.save_alt,
            ['inventory.manage'],
            () async => [
              pick('template', t('Template', 'قالب', 'نمونه'), {
                'medicine': t('Medicines', 'دواها', 'درمل'),
                'inventory': t('Inventory', 'موجودی', 'زېرمتون'),
              }),
            ],
            (o, v) async {
              final medicine = v['template'] == 'medicine';
              if (!await StandaloneCsvFiles.save(
                medicine ? 'medicines-template.csv' : 'inventory-template.csv',
                medicine
                    ? o.medicineCsvTemplate()
                    : await o.inventoryCsvTemplate(),
              )) {
                throw StateError('Save cancelled.');
              }
            },
          ),
          action(
            t('Copy CSV template', 'کپی قالب CSV', 'د CSV نمونه کاپي کړئ'),
            Icons.copy,
            ['inventory.manage'],
            () async => [
              pick('template', t('Template', 'قالب', 'نمونه'), {
                'medicine': t('Medicines', 'دواها', 'درمل'),
                'inventory': t('Inventory', 'موجودی', 'زېرمتون'),
              }),
            ],
            (o, v) async {
              await Clipboard.setData(
                ClipboardData(
                  text: v['template'] == 'medicine'
                      ? o.medicineCsvTemplate()
                      : await o.inventoryCsvTemplate(),
                ),
              );
            },
          ),
          action(
            t(
              'Save grouped correction template',
              'ذخیره قالب اصلاح گروهی',
              'د ډله ییز سمون نمونه خوندي کړئ',
            ),
            Icons.save_alt,
            ['purchases.manage'],
            () async => [
              pick(
                'group',
                t(
                  'Original purchase group',
                  'گروه خرید اصلی',
                  'اصلي پېرود ډله',
                ),
                await choices(
                  "SELECT id,number||' · AFN '||total AS label FROM local_standalone_purchase_groups ORDER BY number",
                ),
              ),
            ],
            (o, v) async {
              if (!await StandaloneCsvFiles.save(
                'purchase-correction.csv',
                await o.groupedCorrectionTemplate(v['group']!),
              )) {
                throw StateError('Save cancelled.');
              }
            },
          ),
          action(
            t(
              'Copy grouped correction template',
              'کپی قالب اصلاح گروهی',
              'د ډله ییز سمون نمونه کاپي کړئ',
            ),
            Icons.copy,
            ['purchases.manage'],
            () async => [
              pick(
                'group',
                t(
                  'Original purchase group',
                  'گروه خرید اصلی',
                  'اصلي پېرود ډله',
                ),
                await choices(
                  "SELECT id,number||' · AFN '||total AS label FROM local_standalone_purchase_groups ORDER BY number",
                ),
              ),
            ],
            (o, v) async {
              await Clipboard.setData(
                ClipboardData(
                  text: await o.groupedCorrectionTemplate(v['group']!),
                ),
              );
            },
          ),
          action(
            t(
              'Correct unpaid purchase group',
              'اصلاح گروه خرید پرداخت‌نشده',
              'د ناتادیه پېرود ډلې سمون',
            ),
            Icons.edit_note,
            [
              'inventory.adjust',
              'inventory.manage',
              'purchases.manage',
              'accounting.manage',
            ],
            () async => [
              pick(
                'group',
                t(
                  'Original purchase group',
                  'گروه خرید اصلی',
                  'اصلي پېرود ډله',
                ),
                await choices(
                  "SELECT id,number||' · AFN '||total AS label FROM local_standalone_purchase_groups ORDER BY number",
                ),
              ),
              text(
                'number',
                t('New receipt number', 'شماره رسید جدید', 'د نوي رسید شمېره'),
              ),
              text(
                'csv',
                t(
                  'Paste corrected group CSV',
                  'متن CSV گروه اصلاح‌شده',
                  'د سمې ډلې CSV متن',
                ),
              ),
              reason,
            ],
            (o, v) async {
              await o.correctPurchaseGroup(
                group: v['group']!,
                replacementNumber: v['number']!,
                csv: v['csv']!,
                reason: v['reason']!,
              );
            },
          ),
          action(
            t(
              'Correct unpaid receipt',
              'اصلاح رسید پرداخت‌نشده',
              'د ناتادیه رسید سمون',
            ),
            Icons.edit_note,
            [
              'inventory.adjust',
              'inventory.manage',
              'purchases.manage',
              'accounting.manage',
            ],
            () async => [
              pick(
                'invoice',
                t(
                  'Original unpaid invoice',
                  'فاکتور اصلی پرداخت‌نشده',
                  'اصلي ناتادیه بل',
                ),
                await choices(
                  "SELECT f.id,f.number||' · AFN '||f.total AS label FROM local_finance_invoices f WHERE f.status='open' AND f.is_deleted=0 AND f.paid IN ('0','0.0000') AND NOT EXISTS (SELECT 1 FROM local_standalone_purchase_lines l WHERE l.invoice_id=f.id) ORDER BY f.number",
                ),
              ),
              text(
                'number',
                t('New receipt number', 'شماره رسید جدید', 'د نوي رسید شمېره'),
              ),
              text(
                'lot',
                t(
                  'Batch number (optional)',
                  'شماره بچ (اختیاری)',
                  'د بچ شمېره (اختیاري)',
                ),
                optional: true,
              ),
              quantity,
              text(
                'cost',
                t(
                  'Corrected unit cost',
                  'قیمت خرید اصلاح‌شده',
                  'سمه د پېرود بیه',
                ),
                numeric: true,
              ),
              text(
                'price',
                t('Sale price', 'قیمت فروش', 'د پلور بیه'),
                numeric: true,
              ),
              text(
                'expiry',
                t(
                  'Expiry (YYYY-MM-DD)',
                  'انقضا (YYYY-MM-DD)',
                  'د ختمېدو نېټه (YYYY-MM-DD)',
                ),
              ),
              reason,
            ],
            (o, v) async {
              await o.correctReceipt(
                invoice: v['invoice']!,
                replacementNumber: v['number']!,
                lot: v['lot'] ?? '',
                quantity: v['quantity']!,
                cost: v['cost']!,
                price: v['price']!,
                expiry: v['expiry']!,
                reason: v['reason']!,
              );
            },
          ),
          action(
            t(
              'Supplier return / credit note',
              'برگشت تامین‌کننده / سند اعتباری',
              'عرضه کوونکي ته بېرته / اعتباري سند',
            ),
            Icons.assignment_return_outlined,
            ['inventory.adjust', 'purchases.manage', 'accounting.manage'],
            () async => [
              pick(
                'invoice',
                t('Original invoice', 'بل اصلی', 'اصلي بل'),
                await choices(
                  "SELECT id,number||' · AFN '||total AS label FROM local_finance_invoices WHERE is_deleted=0 AND currency='AFN' AND status NOT IN ('cancelled','draft') AND total NOT IN ('0','0.0000') ORDER BY number",
                ),
              ),
              pick(
                'batch',
                t('Exact original batch', 'بچ اصلی', 'اصلي بسته'),
                await batches(),
              ),
              quantity,
              reason,
              text(
                'refund',
                t(
                  'Actual refund received (AFN; 0 if none)',
                  'مبلغ بازپرداخت دریافت‌شده (افغانی؛ صفر اگر ندارد)',
                  'ترلاسه شوی بېرته ورکړه (افغانۍ؛ که نه وي صفر)',
                ),
                initial: '0',
                numeric: true,
              ),
              pick(
                'refundMethod',
                t(
                  'Refund payment method',
                  'روش بازپرداخت',
                  'د بېرته ورکړې ډول',
                ),
                {
                  'none': t('No refund', 'بدون بازپرداخت', 'بېرته ورکړه نشته'),
                  'cash': t('Cash received', 'نقد دریافتی', 'ترلاسه شوې نغدې'),
                  'bank': t('Bank received', 'دریافت بانکی', 'بانکي ترلاسه'),
                  'mobile': t(
                    'Mobile received',
                    'دریافت موبایلی',
                    'موبایلي ترلاسه',
                  ),
                },
              ),
            ],
            (o, v) async {
              await o.supplierReturn(
                v['batch']!,
                v['invoice']!,
                v['quantity']!,
                v['reason']!,
                refundMethod: v['refundMethod'] == 'none'
                    ? null
                    : v['refundMethod'],
                confirmedRefund: v['refund']!,
              );
            },
          ),
          action(
            t(
              'Write off expired batch',
              'حذف بچ منقضی',
              'ختم شوې بسته حذف کړئ',
            ),
            Icons.delete_outline,
            ['inventory.adjust', 'accounting.manage'],
            () async => [
              pick(
                'batch',
                t('Expired batch', 'بچ منقضی', 'ختم شوې بسته'),
                await batches(),
              ),
              quantity,
              reason,
            ],
            (o, v) async {
              await o.writeOff(v['batch']!, v['quantity']!, v['reason']!);
            },
          ),
          action(
            t('Open cashier shift', 'باز کردن شیفت', 'نوبت خلاص کړئ'),
            Icons.lock_open,
            ['daily_closing.perform'],
            () async => [
              pick('location', t('Location', 'محل', 'ځای'), await locations()),
              text(
                'cash',
                t('Opening cash (AFN)', 'نقد آغاز (AFN)', 'د پیل نغدې (AFN)'),
                initial: '0',
                numeric: true,
              ),
            ],
            (o, v) async {
              await o.openShift(v['location']!, v['cash']!);
            },
          ),
          action(
            t('Close cashier shift', 'بستن شیفت', 'نوبت وتړئ'),
            Icons.lock_outline,
            ['daily_closing.perform'],
            () async => [
              pick(
                'shift',
                t('Open shift', 'شیفت باز', 'خلاص نوبت'),
                await choices(
                  "SELECT s.id,COALESCE(l.name,s.location_id)||' · '||s.business_date AS label FROM local_cashier_shift_cache s LEFT JOIN local_stock_locations l ON l.id=s.location_id WHERE s.status='open'",
                ),
              ),
              text(
                'cash',
                t(
                  'Counted cash (AFN)',
                  'نقد شمارش‌شده (AFN)',
                  'شمېرل شوې نغدې (AFN)',
                ),
                numeric: true,
              ),
              text(
                'notes',
                t('Variance notes', 'یادداشت تفاوت', 'د توپیر یادښت'),
                optional: true,
              ),
            ],
            (o, v) async {
              await o.closeShift(v['shift']!, v['cash']!, v['notes']!);
            },
          ),
          action(
            t(
              'Finalize business day',
              'نهایی کردن روز کاری',
              'کاري ورځ وروستۍ کړئ',
            ),
            Icons.event_available,
            ['daily_closing.perform', 'accounting.manage'],
            () async => [
              pick(
                'shift',
                t(
                  'Closed shift / day',
                  'شیفت بسته / روز',
                  'تړل شوی نوبت / ورځ',
                ),
                await choices(
                  "SELECT s.id,COALESCE(l.name,s.location_id)||' · '||s.business_date AS label FROM local_cashier_shift_cache s LEFT JOIN local_stock_locations l ON l.id=s.location_id WHERE s.status='closed' AND NOT EXISTS(SELECT 1 FROM local_report_closings c WHERE c.location_id=s.location_id AND c.business_date=s.business_date AND c.status='finalized')",
                ),
              ),
              text(
                'cash',
                t(
                  'Counted cash (AFN)',
                  'نقد شمارش‌شده (AFN)',
                  'شمېرل شوې نغدې (AFN)',
                ),
                numeric: true,
              ),
              text(
                'notes',
                t('Variance notes', 'یادداشت تفاوت', 'د توپیر یادښت'),
                optional: true,
              ),
            ],
            (o, v) async {
              final r = await widget.db
                  .customSelect(
                    'SELECT location_id,business_date FROM local_cashier_shift_cache WHERE id=?',
                    variables: [Variable<String>(v['shift']!)],
                  )
                  .getSingle();
              await o.finalizeDay(
                r.read<String>('location_id'),
                r.read<String>('business_date'),
                v['cash']!,
                v['notes']!,
              );
            },
          ),
        ],
      ],
    ),
  );
}

class _JournalView extends StatelessWidget {
  const _JournalView({required this.db});
  final PharmacyDatabase db;
  @override
  Widget build(BuildContext context) => FutureBuilder<List<QueryRow>>(
    future: db
        .customSelect(
          "SELECT entry_id,source_type,business_date,account,debit,credit FROM local_standalone_journal ORDER BY created_at DESC,entry_id,line_no LIMIT 200",
        )
        .get(),
    builder: (context, s) {
      if (s.hasError) return AppErrorView(failure: classifyFailure(s.error!));
      if (!s.hasData) return const LinearProgressIndicator();
      if (s.data!.isEmpty) {
        return Text(
          medicineText(
            context,
            'No local journal entries',
            'ثبت حسابداری محلی وجود ندارد',
            'ځايي حسابداري ثبت نشته',
          ),
        );
      }
      return Column(
        children: [
          for (final row in s.data!)
            ListTile(
              title: Text(row.read<String>('account')),
              subtitle: Text(
                '${row.read<String>("business_date")} · ${row.read<String>("source_type")} · ${row.read<String>("entry_id").substring(0, 8)}',
              ),
              trailing: Text(
                'Dr ${row.read<String>("debit")}\nCr ${row.read<String>("credit")}',
                textAlign: TextAlign.end,
              ),
            ),
        ],
      );
    },
  );
}
