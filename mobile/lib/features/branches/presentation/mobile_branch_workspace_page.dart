import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_session.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_transfer_queue.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_sales_workspace.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

/// A separate, feature-gated branch shell. Legacy screens never receive a
/// branch database or authority. No switch to the old tenant-wide workspace.
class MobileBranchWorkspacePage extends ConsumerStatefulWidget {
  const MobileBranchWorkspacePage({
    super.key,
    required this.registration,
    required this.localeNotifier,
  });
  final MobileRegistration registration;
  final ValueNotifier<AppLocale> localeNotifier;
  @override
  ConsumerState<MobileBranchWorkspacePage> createState() => _State();
}

class _State extends ConsumerState<MobileBranchWorkspacePage>
    with WidgetsBindingObserver {
  late final http.Client _client;
  late final MobileBranchSession _session;
  late final MobileBranchSalesWorkspace _sales;
  late final MobileBranchTransferQueue _commands;
  VerifiedMobileBranchGrant? _grant;
  Timer? _expiry;
  String? _branch, _location;
  bool _busy = false;
  int _generation = 0;
  List<OfflinePosCatalogItem> _catalog = [];
  List<Map<String, dynamic>> _transfers = [];
  Map<String, dynamic>? _report;
  String? _notice;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _client = http.Client();
    final store = ref.read(secureStoreProvider);
    final repo = ref.read(mobileRegistrationRepositoryProvider);
    final grants = MobileBranchGrantStore(store: store, registrations: repo);
    final transport = HttpMobileSyncTransport(_client);
    _session = MobileBranchSession(
      grants: grants,
      registrations: repo,
      transport: transport,
    );
    _sales = MobileBranchSalesWorkspace(
      grants: grants,
      registrations: repo,
      storage: store,
      transport: transport,
    );
    _commands = MobileBranchTransferQueue(grants, _session, store);
    unawaited(_initialize());
  }

  void _clear() {
    _generation++;
    _expiry?.cancel();
    _grant = null;
    _branch = null;
    _location = null;
    _catalog = [];
    _transfers = [];
    _report = null;
    _notice = null;
    _busy = false;
  }

  @override
  void didUpdateWidget(covariant MobileBranchWorkspacePage old) {
    super.didUpdateWidget(old);
    if (old.registration.accessToken != widget.registration.accessToken ||
        old.registration.branchAuthority?['token'] !=
            widget.registration.branchAuthority?['token']) {
      _clear();
      unawaited(_initialize());
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      if (mounted) unawaited(_initialize());
    } else if (mounted) {
      setState(_clear);
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _expiry?.cancel();
    _client.close();
    super.dispose();
  }

  Future<void> _run(Future<void> Function(int) work) async {
    if (_busy) return;
    final generation = ++_generation;
    setState(() {
      _busy = true;
      _notice = null;
    });
    try {
      await work(generation);
    } catch (_) {
      if (mounted && generation == _generation) {
        setState(() {
          _catalog = [];
          _transfers = [];
          _report = null;
          _notice = t(
            'Operation unavailable. Check authorization and connectivity. Pending transactions are retained.',
            'عملیات در دسترس نیست. دسترسی و اتصال را بررسی کنید. معاملات معلق محفوظ است.',
            'عملیات نشته. لاسرسی او اتصال وګورئ. پاتې راکړې ورکړې خوندي دي.',
          );
        });
      }
    } finally {
      if (mounted && generation == _generation) setState(() => _busy = false);
    }
  }

  Future<void> _initialize() => _run((generation) async {
    final grant = await _session.initialize();
    final branch = await _session.selected();
    if (!mounted || generation != _generation) return;
    _expiry?.cancel();
    _expiry = Timer(grant.expiresAt.difference(DateTime.now()), () {
      if (mounted) setState(_clear);
    });
    setState(() {
      _grant = grant;
      _branch = branch;
      final locations = branch == null
          ? <String>{}
          : grant.scope.locationsFor(branch);
      _location = locations.length == 1 ? locations.single : null;
      _catalog = [];
      _transfers = [];
      _report = null;
    });
  });

  Future<void> _select(String branch) => _run((generation) async {
    await _session.select(branch);
    if (!mounted || generation != _generation) return;
    final locations = _grant!.scope.locationsFor(branch);
    setState(() {
      _branch = branch;
      _location = locations.length == 1 ? locations.single : null;
      _catalog = [];
      _transfers = [];
      _report = null;
    });
  });
  Future<void> _stock() => _run((generation) async {
    final branch = _branch!, location = _location!;
    await _sales.refreshStock(branch);
    final rows = await _sales.catalog(branch, location);
    if (mounted && generation == _generation) setState(() => _catalog = rows);
  });
  Future<void> _reconcile() => _run((generation) async {
    final count = await _sales.reconcile(_branch!, includeLegacy: true);
    if (mounted && generation == _generation)
      setState(
        () => _notice =
            t(
              'Acknowledged sales: ',
              'فروشات تایید شده: ',
              'تایید شوي پلورونه: ',
            ) +
            count.toString(),
      );
  });
  Future<void> _loadTransfers() => _run((generation) async {
    final branch = _branch!;
    var more = true;
    for (var i = 0; i < 50 && more; i++) {
      more = await _session.refresh(branch, 'branch_transfers');
    }
    if (more) throw StateError('Incomplete transfer pages');
    final rows = await _session.read(branch, 'branch_transfers');
    if (mounted && generation == _generation) setState(() => _transfers = rows);
  });
  Future<void> _requestTransfer() => _run((generation) async {
    final branch = _branch!, grant = _grant!;
    var more = true;
    for (var i = 0; i < 100 && more; i++) {
      more = await _session.refresh(branch, 'inventory');
    }
    if (more) throw const FormatException('Incomplete stock pages');
    final inventory = (await _session.read(branch, 'inventory'))
        .where(
          (r) =>
              r['status'] == 'active' &&
              FixedDecimal.parse(r['available_quantity'].toString()).isPositive,
        )
        .toList();
    if (!mounted || generation != _generation) return;
    String? batchId, destinationId;
    final quantity = TextEditingController();
    try {
      final ok = await showDialog<bool>(
        context: context,
        builder: (ctx) => StatefulBuilder(
          builder: (ctx, update) {
            final batch = inventory
                .where((r) => r['id'] == batchId)
                .firstOrNull;
            return AlertDialog(
              title: Text(
                t(
                  'Request stock transfer',
                  'درخواست انتقال موجودی',
                  'د موجودۍ لېږد غوښتنه',
                ),
              ),
              content: SingleChildScrollView(
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    DropdownButton<String>(
                      isExpanded: true,
                      value: batchId,
                      hint: Text(t('Source batch', 'بچ منبع', 'د سرچینې بچ')),
                      items: [
                        for (final r in inventory)
                          DropdownMenuItem(
                            value: r['id'] as String,
                            child: Text(
                              '${r['batch_number']} · ${r['available_quantity']}',
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                      ],
                      onChanged: (v) => update(() {
                        batchId = v;
                        destinationId = null;
                      }),
                    ),
                    DropdownButton<String>(
                      isExpanded: true,
                      value: destinationId,
                      hint: Text(t('Destination', 'مقصد', 'موخه')),
                      items: [
                        for (final e in grant.scope.locations.entries)
                          if (batch != null &&
                              e.key != batch['stock_location_id'])
                            DropdownMenuItem(
                              value: e.key,
                              child: Text(
                                '${grant.scope.branches[e.value.branchId]} · ${e.value.name}',
                                overflow: TextOverflow.ellipsis,
                              ),
                            ),
                      ],
                      onChanged: (v) => update(() => destinationId = v),
                    ),
                    TextField(
                      controller: quantity,
                      keyboardType: const TextInputType.numberWithOptions(
                        decimal: true,
                      ),
                      decoration: InputDecoration(
                        labelText: t('Quantity', 'تعداد', 'شمېر'),
                      ),
                    ),
                  ],
                ),
              ),
              actions: [
                TextButton(
                  onPressed: () => Navigator.pop(ctx, false),
                  child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel),
                ),
                FilledButton(
                  onPressed: batchId == null || destinationId == null
                      ? null
                      : () => Navigator.pop(ctx, true),
                  child: Text(
                    t('Confirm request', 'تایید درخواست', 'غوښتنه تایید کړئ'),
                  ),
                ),
              ],
            );
          },
        ),
      );
      if (ok != true || !mounted || generation != _generation) return;
      final batch = inventory.singleWhere((r) => r['id'] == batchId);
      final amount = FixedDecimal.parse(quantity.text);
      if (!amount.isPositive ||
          amount.compareTo(
                FixedDecimal.parse(batch['available_quantity'].toString()),
              ) >
              0)
        throw const FormatException('Invalid transfer quantity');
      await _commands.submit(branch, 'request', {
        'source_location_id': batch['stock_location_id'],
        'destination_location_id': destinationId,
        'lines': [
          {'source_batch_id': batchId, 'quantity': amount.toString()},
        ],
      });
      if (mounted && generation == _generation)
        setState(() {
          _catalog = [];
          _transfers = [];
          _notice = t(
            'Transfer requested. Refresh transfers.',
            'درخواست ثبت شد. انتقالات را تازه کنید.',
            'غوښتنه ثبت شوه. لېږدونه تازه کړئ.',
          );
        });
    } finally {
      quantity.dispose();
    }
  });

  Future<void> _retryTransfer() => _run((generation) async {
    await _commands.retry();
    if (mounted && generation == _generation)
      setState(
        () => _notice = t(
          'Transfer confirmed. Refresh transfers.',
          'انتقال تایید شد. انتقالات را تازه کنید.',
          'لېږد تایید شو. لېږدونه تازه کړئ.',
        ),
      );
  });

  Future<void> _transition(Map<String, dynamic> row, String action) => _run((
    generation,
  ) async {
    final branch = _branch!;
    final lines = <Map<String, Object?>>[];
    if (action == 'receive') {
      final raw = row['lines'];
      if (raw is! List) throw const FormatException('Missing transfer lines');
      // Receive only quantities explicitly confirmed in the dialog.
      final controllers = <String, TextEditingController>{};
      try {
        for (final line in raw) {
          if (line is Map &&
              line['id'] is String &&
              FixedDecimal.parse(line['in_transit_quantity'].toString())
                  .isPositive) {
            controllers[line['id'] as String] = TextEditingController(
              text: line['in_transit_quantity'].toString(),
            );
          }
        }
        final ok = await showDialog<bool>(
          context: context,
          builder: (ctx) => AlertDialog(
            title: Text(
              t(
                'Confirm receipt quantities',
                'تایید تعداد دریافتی',
                'ترلاسه شوې اندازه تایید کړئ',
              ),
            ),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  for (final e in controllers.entries)
                    TextField(
                      controller: e.value,
                      decoration: InputDecoration(labelText: e.key),
                      keyboardType: const TextInputType.numberWithOptions(
                        decimal: true,
                      ),
                    ),
                ],
              ),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(ctx, false),
                child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel),
              ),
              FilledButton(
                onPressed: () => Navigator.pop(ctx, true),
                child: Text(t('Confirm', 'تایید', 'تایید')),
              ),
            ],
          ),
        );
        if (ok != true || !mounted || generation != _generation) return;
        for (final e in controllers.entries) {
          final q = FixedDecimal.parse(e.value.text);
          if (q.isNegative) throw const FormatException('Invalid receipt');
          if (q.isPositive)
            lines.add({'line_id': e.key, 'quantity': q.toString()});
        }
        if (lines.isEmpty) throw const FormatException('No receipt quantity');
      } finally {
        for (final c in controllers.values) c.dispose();
      }
    } else {
      final ok = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text(_action(action)),
          content: Text(
            t(
              'Confirm this stock transfer action.',
              'این اقدام انتقال موجودی را تایید کنید.',
              'د موجودۍ د لېږد اقدام تایید کړئ.',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text(t('Confirm', 'تایید', 'تایید')),
            ),
          ],
        ),
      );
      if (ok != true || !mounted || generation != _generation) return;
    }
    await _commands.submit(branch, action, {
      'lines': lines,
    }, transferId: row['id'] as String);
    if (mounted && generation == _generation)
      setState(() {
        _catalog = [];
        _transfers = [];
        _notice = t(
          'Transfer action confirmed. Refresh stock and transfers.',
          'اقدام انتقال تایید شد. موجودی و انتقالات را تازه کنید.',
          'د لېږد اقدام تایید شو. موجودي او لېږدونه تازه کړئ.',
        );
      });
  });

  String _action(String action) => switch (action) {
    'approve' => t('Approve', 'تایید', 'تایید'),
    'cancel' => t('Cancel', 'لغو', 'لغوه'),
    'dispatch' => t('Dispatch', 'ارسال', 'استول'),
    'receive' => t('Receive', 'دریافت', 'ترلاسه کول'),
    _ => action,
  };
  List<String> _actions(Map<String, dynamic> row) {
    final grant = _grant, branch = _branch;
    if (grant == null || branch == null) return [];
    final locations = grant.scope.locationsFor(branch);
    final source = locations.contains(row['source_location_id']);
    final destination = locations.contains(row['destination_location_id']);
    final both =
        source &&
        grant.scope.locations.containsKey(row['destination_location_id']);
    final status = row['status'];
    final p = grant.scope.permissions;
    return [
      if (both && status == 'requested' && p.contains('transfers.approve'))
        'approve',
      if (both &&
          {'requested', 'approved'}.contains(status) &&
          p.contains('transfers.approve'))
        'cancel',
      if (source && status == 'approved' && p.contains('transfers.dispatch'))
        'dispatch',
      if (destination &&
          {'in_transit', 'partially_received'}.contains(status) &&
          p.contains('transfers.receive'))
        'receive',
    ];
  }

  Future<void> _loadReport() => _run((generation) async {
    final today = DateTime.now();
    final dates = await showDateRangePicker(
      context: context,
      firstDate: today.subtract(const Duration(days: 365)),
      lastDate: today,
      initialDateRange: DateTimeRange(start: today, end: today),
    );
    if (dates == null || !mounted || generation != _generation) return;
    String date(DateTime d) => d.toIso8601String().substring(0, 10);
    final result = await _session.report(
      _branch!,
      date(dates.start),
      date(dates.end),
    );
    if (mounted && generation == _generation) setState(() => _report = result);
  });
  Future<void> _sell(OfflinePosCatalogItem item) => _run((generation) async {
    final quantity = TextEditingController(text: '1');
    final prescription = TextEditingController();
    try {
      final confirmed = await showDialog<bool>(
        context: context,
        builder: (ctx) => AlertDialog(
          title: Text(item.brandName),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text('${item.salePrice.compact} AFN'),
              TextField(
                controller: quantity,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: InputDecoration(
                  labelText: t('Quantity', 'تعداد', 'شمېر'),
                ),
              ),
              if (item.prescriptionRequired == true)
                TextField(
                  controller: prescription,
                  decoration: InputDecoration(
                    labelText: t(
                      'Prescription reference',
                      'شماره نسخه',
                      'نسخې شمېره',
                    ),
                  ),
                ),
              Text(
                t(
                  'Confirm a cash sale at the displayed unit price.',
                  'فروش نقدی به قیمت واحد نمایش داده شده را تایید کنید.',
                  'په ښودل شوې بیه نغدي پلور تایید کړئ.',
                ),
              ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: Text(
                t(
                  'Confirm cash sale',
                  'تایید فروش نقدی',
                  'نغدي پلور تایید کړئ',
                ),
              ),
            ),
          ],
        ),
      );
      if (confirmed != true || !mounted || generation != _generation) return;
      final amount = FixedDecimal.parse(quantity.text);
      if (!amount.isPositive) throw const FormatException('Invalid quantity');
      final result = await _sales.checkout(
        _branch!,
        OfflinePosCheckoutRequest(
          stockLocationId: _location!,
          cashierUserId: _grant!.scope.userId,
          permissions: _grant!.scope.permissions,
          lines: [
            OfflinePosLineInput(
              medicineId: item.medicineId,
              quantity: amount.toString(),
              unitPrice: item.salePrice.toString(),
            ),
          ],
          payments: [
            OfflinePosPaymentInput(
              method: 'cash',
              amount: amount.multiply(item.salePrice).toString(),
            ),
          ],
          prescriptionReference: prescription.text,
        ),
      );
      final rows = await _sales.catalog(_branch!, _location!);
      if (mounted && generation == _generation)
        setState(() {
          _catalog = rows;
          _notice =
              t('Saved locally: ', 'ذخیره شد: ', 'خوندي شو: ') +
              result.total.compact +
              ' AFN';
        });
    } finally {
      quantity.dispose();
      prescription.dispose();
    }
  });

  @override
  Widget build(BuildContext context) {
    final g = _grant, b = _branch, l = _location;
    final allowed = g?.scope.permissions ?? {};
    return Scaffold(
      appBar: AppBar(
        title: Text(
          t('Branch workspace', 'محیط کاری شعبه', 'د څانګې کاري ځای'),
        ),
        actions: [
          PopupMenuButton<AppLocale>(
            icon: const Icon(Icons.language),
            onSelected: (v) => widget.localeNotifier.value = v,
            itemBuilder: (_) => [
              for (final v in AppLocale.values)
                PopupMenuItem(value: v, child: Text(v.label)),
            ],
          ),
        ],
      ),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            Text(
              widget.registration.tenantName,
              style: Theme.of(context).textTheme.titleLarge,
            ),
            Text(widget.registration.userName),
            OutlinedButton.icon(
              onPressed: _busy ? null : _initialize,
              icon: const Icon(Icons.refresh),
              label: Text(
                t(
                  'Verify branch access',
                  'تایید دسترسی شعبه',
                  'د څانګې لاسرسی تایید کړئ',
                ),
              ),
            ),
            if (_busy) const LinearProgressIndicator(),
            if (_notice != null) Text(_notice!),
            if (g == null)
              Text(
                t(
                  'Valid signed branch permission required. Connect to renew.',
                  'مجوز امضا شده لازم است. برای تمدید وصل شوید.',
                  'لاسلیک شوی اجازه اړینه ده. د نوي کولو لپاره وصل شئ.',
                ),
              ),
            if (g != null) ...[
              DropdownButton<String>(
                isExpanded: true,
                value: b,
                hint: Text(t('Select branch', 'انتخاب شعبه', 'څانګه وټاکئ')),
                items: [
                  for (final e in g.scope.branches.entries)
                    if (g.scope.locationsFor(e.key).isNotEmpty)
                      DropdownMenuItem(value: e.key, child: Text(e.value)),
                ],
                onChanged: _busy
                    ? null
                    : (v) {
                        if (v != null) unawaited(_select(v));
                      },
              ),
              if (b != null) ...[
                DropdownButton<String>(
                  isExpanded: true,
                  value: l,
                  hint: Text(t('Stock location', 'موقعیت گدام', 'د ګدام ځای')),
                  items: [
                    for (final id in g.scope.locationsFor(b))
                      DropdownMenuItem(
                        value: id,
                        child: Text(g.scope.locations[id]!.name),
                      ),
                  ],
                  onChanged: _busy
                      ? null
                      : (v) => setState(() {
                          _location = v;
                          _catalog = [];
                        }),
                ),
                if (allowed.contains('pos.sell')) ...[
                  FilledButton(
                    onPressed: _busy || l == null ? null : _stock,
                    child: Text(
                      t(
                        'Refresh branch stock',
                        'تازه‌سازی موجودی شعبه',
                        'د څانګې موجودي تازه کړئ',
                      ),
                    ),
                  ),
                  OutlinedButton(
                    onPressed: _busy ? null : _reconcile,
                    child: Text(
                      t(
                        'Reconcile pending sales',
                        'تطبیق فروشات معلق',
                        'پاتې پلورونه برابر کړئ',
                      ),
                    ),
                  ),
                  for (final item in _catalog)
                    ListTile(
                      title: Text(item.brandName),
                      subtitle: Text(
                        '${item.availableQuantity.compact} · ${item.salePrice.compact} AFN',
                      ),
                      trailing: IconButton(
                        onPressed: _busy ? null : () => _sell(item),
                        icon: const Icon(Icons.point_of_sale),
                      ),
                    ),
                ],
                if (allowed.contains('transfers.request'))
                  OutlinedButton(
                    onPressed: _busy ? null : _requestTransfer,
                    child: Text(
                      t(
                        'Request stock transfer',
                        'درخواست انتقال موجودی',
                        'د موجودۍ لېږد غوښتنه',
                      ),
                    ),
                  ),
                if (allowed.any((p) => p.startsWith('transfers.')))
                  OutlinedButton(
                    onPressed: _busy ? null : _loadTransfers,
                    child: Text(
                      t('Stock transfers', 'انتقال موجودی', 'د موجودۍ لېږد'),
                    ),
                  ),
                if (allowed.any((p) => p.startsWith('transfers.')))
                  OutlinedButton(
                    onPressed: _busy ? null : _retryTransfer,
                    child: Text(
                      t(
                        'Retry pending transfer',
                        'تلاش دوباره انتقال معلق',
                        'پاتې لېږد بیا هڅه کړئ',
                      ),
                    ),
                  ),
                for (final row in _transfers)
                  ListTile(
                    title: Text(row['status'].toString()),
                    subtitle: Text(row['id'].toString()),
                    trailing: _actions(row).isEmpty
                        ? null
                        : PopupMenuButton<String>(
                            enabled: !_busy,
                            onSelected: (action) =>
                                unawaited(_transition(row, action)),
                            itemBuilder: (_) => [
                              for (final action in _actions(row))
                                PopupMenuItem(
                                  value: action,
                                  child: Text(_action(action)),
                                ),
                            ],
                          ),
                  ),
                if (allowed.contains('reports.view'))
                  OutlinedButton(
                    onPressed: _busy ? null : _loadReport,
                    child: Text(
                      t('Financial report', 'گزارش مالی', 'مالي راپور'),
                    ),
                  ),
                if (_report != null)
                  for (final entry
                      in (_report!['total'] as Map<String, dynamic>).entries)
                    ListTile(
                      title: Text(entry.key.replaceAll('_', ' ')),
                      trailing: Text(entry.value.toString()),
                    ),
              ],
            ],
          ],
        ),
      ),
    );
  }
}
