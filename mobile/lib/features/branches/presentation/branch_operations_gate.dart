import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command_journal.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_pos_workspace.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_read_workspace.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_transfer_journal.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/branches/presentation/branch_transactions_screen.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

/// Integration build only. A grant-bearing or previously enrolled branch
/// session must never fall back to the tenant-wide app shell.
class BranchOperationsGate extends ConsumerWidget {
  const BranchOperationsGate({required this.child, super.key});
  final Widget child;
  static const enabled = bool.fromEnvironment('DARMALTOON_BRANCH_OPERATIONS');

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final registration = ref.watch(mobileRegistrationProvider).value;
    if (registration == null || registration.standalone) return child;
    if (!enabled && !registration.releasedProtocol) return child;
    if (!enabled && registration.branchAuthority == null) {
      return _PriorBranchGate(registration: registration, child: child);
    }
    return BranchOperationsPanel(
      key: ValueKey((
        registration.tenantId,
        registration.userId,
        registration.activationId,
        registration.deviceId,
      )),
      registration: registration,
    );
  }
}

class _PriorBranchGate extends ConsumerWidget {
  const _PriorBranchGate({required this.registration, required this.child});
  final MobileRegistration registration;
  final Widget child;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final prior = ref.watch(_branchHistoryProvider);
    return prior.when(
      loading: () =>
          const Scaffold(body: Center(child: CircularProgressIndicator())),
      error: (error, _) => Scaffold(
        body: Center(child: AppErrorView(failure: classifyFailure(error))),
      ),
      data: (hasHistory) => hasHistory
          ? BranchOperationsPanel(registration: registration)
          : child,
    );
  }
}

final _branchHistoryProvider = FutureProvider.autoDispose<bool>(
  (ref) async =>
      await ref
          .watch(secureStoreProvider)
          .read(MobileBranchGrantStore.storageKey) !=
      null,
);

class BranchOperationsPanel extends ConsumerStatefulWidget {
  const BranchOperationsPanel({required this.registration, super.key});
  final MobileRegistration registration;
  @override
  ConsumerState<BranchOperationsPanel> createState() =>
      _BranchOperationsPanelState();
}

class _BranchOperationsPanelState extends ConsumerState<BranchOperationsPanel>
    with WidgetsBindingObserver {
  late final http.Client _client;
  late final HttpMobileSyncTransport _transport;
  late final MobileBranchGrantStore _grants;
  late final MobileBranchPosWorkspace _pos;
  late final MobileBranchReadWorkspace _reads;
  late final MobileBranchTransferJournal _transfers;
  final _query = TextEditingController();
  final _qty = TextEditingController(text: '1');
  final _prescription = TextEditingController();
  final _adjustedCash = TextEditingController();
  final _receiptQty = TextEditingController(text: '1');
  VerifiedMobileBranchGrant? _grant;
  String? _branch, _location, _medicine, _message, _destination, _batch;
  List<OfflinePosCatalogItem> _catalog = [];
  final _cart = <String, OfflinePosLineInput>{};
  List<Map<String, dynamic>> _transferRows = [], _stockRows = [];
  Map<String, dynamic>? _report;
  bool _busy = false, _pendingCommand = false;
  Timer? _timer;
  int _generation = 0;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    final store = ref.read(secureStoreProvider),
        repo = ref.read(mobileRegistrationRepositoryProvider);
    _client = http.Client();
    _transport = HttpMobileSyncTransport(_client);
    _grants = MobileBranchGrantStore(store: store, registrations: repo);
    _pos = MobileBranchPosWorkspace.cloud(
      grants: _grants,
      registrations: repo,
      store: store,
      transport: _transport,
    );
    _reads = MobileBranchReadWorkspace(
      grants: _grants,
      loadPage: (grant, stream, cursor) async {
        final current = await repo.load();
        if (current == null ||
            !grant.scope.matches(current) ||
            !current.releasedProtocol) {
          throw const MobileSyncException('Branch session changed.');
        }
        return _transport.pullBranchPreview(
          registration: current,
          scope: grant.scope,
          stream: stream,
          cursor: cursor,
        );
      },
    );
    _transfers = MobileBranchTransferJournal(_grants, repo, store, _transport);
    _timer = Timer.periodic(const Duration(seconds: 1), (_) {
      final grant = _grant;
      if (grant != null && !DateTime.now().toUtc().isBefore(grant.expiresAt)) {
        _lock();
      }
    });
    unawaited(_load());
  }

  @override
  void didUpdateWidget(covariant BranchOperationsPanel old) {
    super.didUpdateWidget(old);
    if (old.registration.accessToken != widget.registration.accessToken ||
        old.registration.branchAuthority?['token'] !=
            widget.registration.branchAuthority?['token']) {
      _lock();
      unawaited(_load());
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      unawaited(_load());
    } else {
      _lock();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _timer?.cancel();
    _client.close();
    _query.dispose();
    _qty.dispose();
    _prescription.dispose();
    _adjustedCash.dispose();
    _receiptQty.dispose();
    super.dispose();
  }

  void _clearData() {
    _catalog = [];
    _cart.clear();
    _transferRows = [];
    _stockRows = [];
    _report = null;
    _medicine = null;
    _destination = null;
    _batch = null;
    _prescription.clear();
    _adjustedCash.clear();
  }

  void _lock() {
    _generation++;
    if (mounted) {
      setState(() {
        _grant = null;
        _branch = null;
        _location = null;
        _clearData();
        _busy = false;
        _pendingCommand = false;
      });
    }
  }

  Future<void> _load() async {
    final g = ++_generation;
    if (!mounted) return;
    setState(() => _busy = true);
    try {
      await _grants.installCurrentReleased();
      final grant = await _grants.authorize();
      final pending = await _transfers.hasPending();
      if (!mounted || g != _generation) return;
      setState(() {
        _grant = grant;
        _branch = grant.scope.defaultBranchId;
        if (_branch != null) {
          final locations = grant.scope.locationsFor(_branch!);
          _location = locations.length == 1 ? locations.single : null;
        }
        _pendingCommand = pending;
        _message = null;
        _busy = false;
      });
    } catch (error) {
      reportAppFailure(FailureArea.branches, error);
      if (mounted && g == _generation) {
        setState(() {
          _grant = null;
          _busy = false;
          _message = t(
            'Branch authority unavailable. Verify online.',
            'دسترسی شعبه موجود نیست. آنلاین تایید کنید.',
            'د څانګې اجازه نشته. انلاین تایید کړئ.',
          );
        });
      }
    }
  }

  Future<void> _run(
    Future<void> Function(VerifiedMobileBranchGrant grant) action,
  ) async {
    if (_busy) return;
    final generation = _generation;
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      final grant = await _grants.authorize();
      if (_grant == null ||
          grant.scope.revision != _grant!.scope.revision ||
          grant.issuedAt != _grant!.issuedAt) {
        throw const MobileSyncException('Branch authority changed.');
      }
      await action(grant);
      await _grants.authorize();
    } catch (error) {
      reportAppFailure(FailureArea.branches, error);
      try {
        await _grants.authorize();
      } catch (_) {
        if (mounted && generation == _generation) {
          _lock();
          setState(
            () => _message = t(
              'Branch access expired or was revoked. Verify online.',
              'دسترسی شعبه منقضی یا لغو شد.',
              'د څانګې اجازه ختمه یا لغوه شوه.',
            ),
          );
        }
        return;
      }
      if (mounted && generation == _generation) {
        setState(() {
          _message = t(
            'Operation not confirmed. Original saved transactions are retained. Refresh or retry.',
            'عملیات تایید نشد. معاملات اصلی حفظ شده‌اند. دوباره تلاش کنید.',
            'عملیات تایید نه شول. اصلي ثبت شوې راکړې ورکړې ساتل شوې دي.',
          );
        });
      }
    } finally {
      if (mounted && generation == _generation) {
        try {
          final pending = await _transfers.hasPending();
          if (mounted && generation == _generation) {
            setState(() => _pendingCommand = pending);
          }
        } catch (_) {}
        if (mounted && generation == _generation) setState(() => _busy = false);
      }
    }
  }

  Future<void> _renew() async {
    if (_busy) return;
    final repo = ref.read(mobileRegistrationRepositoryProvider);
    setState(() => _busy = true);
    try {
      final current = await repo.load();
      if (current == null || !current.releasedProtocol) {
        throw const FormatException('Released registration required.');
      }
      final next = await _transport.refreshSession(
        endpoint: ReleasedMobileProtocol.endpoint,
        registration: current,
      );
      if (!await repo.replaceIfCurrent(current, next)) {
        throw const FormatException('Registration changed.');
      }
      if (mounted) {
        _lock();
        ref.invalidate(mobileRegistrationProvider);
        await _load();
      }
    } catch (error) {
      reportAppFailure(FailureArea.branches, error);
      if (mounted) {
        _lock();
        setState(
          () => _message = t(
            'Online verification failed.',
            'تایید آنلاین ناموفق بود.',
            'انلاین تایید ناکام شو.',
          ),
        );
      }
    }
  }

  Future<void> _search() async {
    final generation = _generation, branch = _branch, location = _location;
    if (branch == null || location == null) return;
    final rows = await _pos.catalog(branch, location, _query.text);
    if (mounted && generation == _generation) {
      setState(() {
        _catalog = rows;
        _medicine = null;
      });
    }
  }

  void _chooseBranch(String? branch) {
    if (_busy || _cart.isNotEmpty) return;
    _generation++;
    setState(() {
      _clearData();
      _branch = branch;
      final locations = branch == null
          ? <String>{}
          : _grant!.scope.locationsFor(branch);
      _location = locations.length == 1 ? locations.single : null;
    });
  }

  Future<void> _sync() => _run((grant) async {
    final g = _generation, branch = _branch!;
    final status = await _pos.syncSales(branch);
    if (status.pending != 0 || status.rejected != 0) {
      if (mounted && g == _generation) {
        setState(
          () => _message =
              'Pending: ${status.pending} · Rejected: ${status.rejected}',
        );
      }
      return;
    }
    await _pos.prepare(branch);
    await _search();
    if (mounted && g == _generation) {
      setState(
        () => _message = t(
          'Branch stock synchronized.',
          'موجودی شعبه همگام شد.',
          'د څانګې ذخیره همغږې شوه.',
        ),
      );
    }
  });
  Future<void> _reconcile() => _run((grant) async {
    final g = _generation;
    final count = await _pos.reconcileRetainedSales(_branch!);
    if (mounted && g == _generation) {
      setState(() {
        _catalog = [];
        _medicine = null;
        _message = t(
          'Original sales reconciled: $count. Refresh stock.',
          'فروش‌های اصلی همگام شد: $count. موجودی را تازه کنید.',
          'اصلي پلور همغږي شو: $count. ذخیره تازه کړئ.',
        );
      });
    }
  });
  FixedDecimal get _total => _cart.values.fold(
    FixedDecimal.zero,
    (sum, line) =>
        sum +
        FixedDecimal.parse(line.quantity)
            .multiply(FixedDecimal.parse(line.unitPrice)),
  );
  void _add() {
    try {
      final item = _catalog.singleWhere((row) => row.medicineId == _medicine);
      final quantity = FixedDecimal.parse(_qty.text);
      if (!quantity.isPositive ||
          quantity.compareTo(item.availableQuantity) > 0) {
        throw const FormatException('Invalid quantity.');
      }
      setState(() {
        _adjustedCash.clear();
        _cart[item.medicineId] = OfflinePosLineInput(
          medicineId: item.medicineId,
          quantity: quantity.toString(),
          unitPrice: item.salePrice.toString(),
        );
      });
    } catch (_) {
      setState(
        () => _message = t(
          'Check the quantity.',
          'مقدار را بررسی کنید.',
          'مقدار وګورئ.',
        ),
      );
    }
  }

  Future<void> _sell() => _run((grant) async {
    final g = _generation;
    final text = _adjustedCash.text.trim();
    FixedDecimal? target;
    if (text.isNotEmpty) {
      try {
        if (!widget.registration.canStageBranchWalkInAdjustment ||
            !grant.scope.permissions.contains('pos.price_override')) {
          throw const FormatException('Adjustment unavailable.');
        }
        target = FixedDecimal.parse(text);
        if (!target.isPositive || target.compareTo(_total) < 0) {
          throw const FormatException('Invalid adjusted total.');
        }
      } on FormatException {
        if (mounted) {
          setState(() {
            _message = t(
              'Check the adjusted cash total and permissions.',
              'مجموع نقد تعدیل شده و دسترسی را بررسی کنید.',
              'سم شوی نغدي مجموع او اجازه وګورئ.',
            );
          });
        }
        return;
      }
    }
    final result = await _pos.checkout(
      _branch!,
      OfflinePosCheckoutRequest(
        stockLocationId: _location!,
        cashierUserId: grant.scope.userId,
        permissions: grant.scope.permissions,
        lines: _cart.values.toList(),
        payments: [
          OfflinePosPaymentInput(
            method: 'cash',
            amount: (target ?? _total).toString(),
          ),
        ],
        prescriptionReference: _prescription.text,
        walkInTotal: target?.toString(),
      ),
    );
    if (!mounted || g != _generation) return;
    setState(() {
      _cart.clear();
      _prescription.clear();
      _adjustedCash.clear();
      _message =
          '${t("Sale saved", "فروش ثبت شد", "پلور ثبت شو")}: ${result.saleLocalId}';
    });
    await _search();
  });
  Future<void> _loadTransfers() => _run((grant) async {
    final g = _generation, branch = _branch!;
    final inventoryAllowed = grant.scope.permissions.any(
      {
        'pos.sell',
        'inventory.manage',
        'medicines.manage',
        'purchases.manage',
      }.contains,
    );
    for (final stream in [
      if (inventoryAllowed) 'inventory',
      'branch_transfers',
    ]) {
      var more = true;
      var pages = 0;
      while (more && pages++ < 200) {
        more = await _reads.refreshPage(branch, stream);
      }
      if (more) {
        throw const MobileSyncException('Transfer snapshot incomplete.');
      }
    }
    final stock = inventoryAllowed
            ? await _reads.rows(branch, 'inventory')
            : <Map<String, dynamic>>[],
        rows = await _reads.rows(branch, 'branch_transfers');
    if (mounted && g == _generation) {
      setState(() {
        _stockRows = stock;
        _transferRows = rows;
        _batch = null;
      });
    }
  });
  Future<void> _finance() => _run((grant) async {
    final current = await ref.read(mobileRegistrationRepositoryProvider).load();
    if (current == null) {
      throw const MobileSyncException('Registration unavailable.');
    }
    final g = _generation;
    final now = DateTime.now();
    String date(DateTime d) => d.toIso8601String().substring(0, 10);
    final report = await _transport.branchFinancialReport(
      registration: current,
      scope: grant.scope,
      branchId: _branch!,
      from: date(DateTime(now.year, now.month, 1)),
      to: date(now),
    );
    if (mounted && g == _generation) setState(() => _report = report);
  });
  Future<void> _transfer(
    String? id,
    String? action,
    Map<String, Object?> payload,
  ) => _run((grant) async {
    final g = _generation;
    await _transfers.submit(
      branch: _branch!,
      transfer: id,
      action: action,
      payload: payload,
    );
    if (mounted && g == _generation) {
      setState(() {
        _catalog = [];
        _medicine = null;
        _transferRows = [];
        _stockRows = [];
        _batch = null;
        _message = t(
          'Transfer confirmed. Refresh stock and transfers.',
          'انتقال تایید شد. موجودی و انتقالات را تازه کنید.',
          'لېږد تایید شو. ذخیره او لېږدونه تازه کړئ.',
        );
      });
    }
  });
  @override
  Widget build(BuildContext context) {
    final grant = _grant,
        scope = grant?.scope,
        branch = _branch,
        location = _location;
    final pos = scope?.permissions.contains('pos.sell') ?? false;
    final canAdjust =
        widget.registration.canStageBranchWalkInAdjustment &&
        (scope?.permissions.contains('pos.price_override') ?? false);
    final canTransfer =
        scope?.permissions.any((p) => p.startsWith('transfers.')) ?? false;
    final enabled = !_busy && scope != null && branch != null;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          t('Branch workspace', 'محیط کاری شعبه', 'د څانګې کاري ځای'),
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
            if (_busy) const LinearProgressIndicator(),
            if (_message != null)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 8),
                child: Text(_message!),
              ),
            OutlinedButton(
              onPressed: _busy ? null : _renew,
              child: Text(
                t(
                  'Verify branch access online',
                  'تایید آنلاین دسترسی شعبه',
                  'د څانګې انلاین تایید',
                ),
              ),
            ),
            if (scope != null) ...[
              Text(
                '${t("Access until", "دسترسی تا", "لاسرسی تر")}: ${grant!.expiresAt.toLocal()}',
              ),
              DropdownButtonFormField<String>(
                key: ValueKey(('branch', branch)),
                initialValue: branch,
                isExpanded: true,
                decoration: InputDecoration(
                  labelText: t('Branch', 'شعبه', 'څانګه'),
                ),
                items: scope.branches.entries
                    .map(
                      (e) =>
                          DropdownMenuItem(value: e.key, child: Text(e.value)),
                    )
                    .toList(),
                onChanged: _busy || _cart.isNotEmpty ? null : _chooseBranch,
              ),
              if (branch != null) ...[
                DropdownButtonFormField<String>(
                  key: ValueKey((branch, location)),
                  initialValue: location,
                  isExpanded: true,
                  decoration: InputDecoration(
                    labelText: t('Stock location', 'محل ذخیره', 'د ذخیرې ځای'),
                  ),
                  items: scope
                      .locationsFor(branch)
                      .map(
                        (id) => DropdownMenuItem(
                          value: id,
                          child: Text(scope.locations[id]!.name),
                        ),
                      )
                      .toList(),
                  onChanged: _busy || _cart.isNotEmpty
                      ? null
                      : (id) => setState(() {
                          _location = id;
                          _catalog = [];
                          _medicine = null;
                          _batch = null;
                        }),
                ),
                if (pos) ...[
                  const Divider(),
                  Text(
                    t('Cash POS', 'فروش نقدی', 'نغدي پلور'),
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  OutlinedButton(
                    onPressed: enabled && _cart.isEmpty ? _reconcile : null,
                    child: Text(
                      t(
                        'Reconcile original sales',
                        'همگام‌سازی فروش‌های اصلی',
                        'اصلي پلور همغږي کړئ',
                      ),
                    ),
                  ),
                  FilledButton(
                    onPressed: enabled && _cart.isEmpty ? _sync : null,
                    child: Text(
                      t(
                        'Sync sales and stock',
                        'همگام‌سازی فروش و موجودی',
                        'پلور او ذخیره همغږي کړئ',
                      ),
                    ),
                  ),
                  TextField(
                    controller: _query,
                    decoration: InputDecoration(
                      labelText: t(
                        'Search medicine',
                        'جستجوی دوا',
                        'درمل ولټوئ',
                      ),
                    ),
                    onSubmitted: (_) => unawaited(_run((_) => _search())),
                  ),
                  OutlinedButton(
                    onPressed: enabled && location != null
                        ? () => _run((_) => _search())
                        : null,
                    child: Text(
                      t(
                        'Search cached stock',
                        'جستجوی موجودی ذخیره‌شده',
                        'خوندي شوې ذخیره ولټوئ',
                      ),
                    ),
                  ),
                  DropdownButtonFormField<String>(
                    key: ValueKey((_catalog.length, _medicine)),
                    initialValue: _medicine,
                    isExpanded: true,
                    items: _catalog
                        .map(
                          (m) => DropdownMenuItem(
                            value: m.medicineId,
                            child: Text(
                              '${m.brandName} · ${m.salePrice.compact} AFN · ${m.availableQuantity.compact}',
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                        )
                        .toList(),
                    onChanged: enabled
                        ? (id) => setState(() => _medicine = id)
                        : null,
                  ),
                  TextField(
                    controller: _qty,
                    keyboardType: const TextInputType.numberWithOptions(
                      decimal: true,
                    ),
                    decoration: InputDecoration(
                      labelText: t('Quantity', 'مقدار', 'مقدار'),
                    ),
                  ),
                  OutlinedButton(
                    onPressed: enabled && _medicine != null ? _add : null,
                    child: Text(
                      t('Add to cart', 'افزودن به سبد', 'سبد ته زیات کړئ'),
                    ),
                  ),
                  for (final line in _cart.values)
                    ListTile(
                      title: Text(
                        _catalog
                                .where((m) => m.medicineId == line.medicineId)
                                .firstOrNull
                                ?.brandName ??
                            line.medicineId,
                      ),
                      subtitle: Text(
                        '${line.quantity} × ${line.unitPrice} AFN',
                      ),
                      trailing: IconButton(
                        onPressed: _busy
                            ? null
                            : () => setState(() {
                                _adjustedCash.clear();
                                _cart.remove(line.medicineId);
                              }),
                        icon: const Icon(Icons.remove_circle_outline),
                      ),
                    ),
                  TextField(
                    controller: _prescription,
                    decoration: InputDecoration(
                      labelText: t(
                        'Prescription reference (if required)',
                        'شماره نسخه (در صورت نیاز)',
                        'د نسخې شمېره (که اړینه وي)',
                      ),
                    ),
                  ),
                  if (canAdjust && _cart.isNotEmpty)
                    TextField(
                      controller: _adjustedCash,
                      enabled: enabled,
                      keyboardType: const TextInputType.numberWithOptions(
                        decimal: true,
                      ),
                      decoration: InputDecoration(
                        labelText: t(
                          'Adjusted cash total (optional)',
                          'مجموع نقد تعدیل شده (اختیاری)',
                          'سم شوی نغدي مجموع (اختیاري)',
                        ),
                        helperText: t(
                          'At least the original total; distributed across items.',
                          'حداقل مجموع اصلی؛ بین اقلام تقسیم می‌شود.',
                          'لږ تر لږه اصلي مجموع؛ پر توکو وېشل کېږي.',
                        ),
                      ),
                    ),
                  FilledButton(
                    onPressed: enabled && _cart.isNotEmpty && location != null
                        ? _sell
                        : null,
                    child: Text(
                      '${t("Complete cash sale", "ثبت فروش نقدی", "نغدي پلور ثبت کړئ")} · ${_total.compact} AFN',
                    ),
                  ),
                ],
                if (location != null)
                  OutlinedButton(
                    onPressed: enabled
                        ? () async {
                            await Navigator.of(context).push<void>(
                              MaterialPageRoute(
                                builder: (_) => BranchTransactionsScreen(
                                  branch: branch,
                                  location: location,
                                  grants: _grants,
                                  reads: _reads,
                                  commands: MobileBranchCommandJournal(
                                    _grants,
                                    ref.read(
                                      mobileRegistrationRepositoryProvider,
                                    ),
                                    ref.read(secureStoreProvider),
                                    _transport,
                                  ),
                                ),
                              ),
                            );
                            if (mounted) await _load();
                          }
                        : null,
                    child: Text(
                      t(
                        'Purchases, payments and closing',
                        'خرید، پرداخت و حساب روزانه',
                        'پېرود، تادیې او ورځنی حساب',
                      ),
                    ),
                  ),
                if (scope.permissions.contains('reports.view')) ...[
                  const Divider(),
                  OutlinedButton(
                    onPressed: enabled ? _finance : null,
                    child: Text(
                      t(
                        'This month’s branch report',
                        'گزارش ماه جاری شعبه',
                        'د دې میاشتې څانګې راپور',
                      ),
                    ),
                  ),
                  if (_report != null) ...[
                    Text('${_report!["from"]} – ${_report!["to"]}'),
                    for (final entry
                        in (_report!['total'] as Map<String, dynamic>).entries)
                      ListTile(
                        dense: true,
                        title: Text(entry.key.replaceAll('_', ' ')),
                        trailing: Text(entry.value.toString()),
                      ),
                  ],
                ],
                if (canTransfer) ...[
                  const Divider(),
                  Text(
                    t('Stock transfers', 'انتقال موجودی', 'د ذخیرې لېږد'),
                    style: Theme.of(context).textTheme.titleMedium,
                  ),
                  if (_pendingCommand)
                    FilledButton(
                      onPressed: enabled
                          ? () => _run((_) async {
                              await _transfers.retry();
                              if (mounted) {
                                setState(() {
                                  _transferRows = [];
                                  _stockRows = [];
                                  _batch = null;
                                });
                              }
                            })
                          : null,
                      child: Text(
                        t(
                          'Retry original command',
                          'تلاش دوباره فرمان اصلی',
                          'اصلي امر بیا هڅه کړئ',
                        ),
                      ),
                    ),
                  OutlinedButton(
                    onPressed: enabled ? _loadTransfers : null,
                    child: Text(
                      t(
                        'Refresh transfers',
                        'تازه‌سازی انتقالات',
                        'لېږدونه تازه کړئ',
                      ),
                    ),
                  ),
                  TextField(
                    controller: _receiptQty,
                    decoration: InputDecoration(
                      labelText: t(
                        'Transfer / receipt quantity',
                        'مقدار انتقال / دریافت',
                        'د لېږد / ترلاسه کولو مقدار',
                      ),
                    ),
                  ),
                  if (scope.permissions.contains('transfers.request') &&
                      location != null) ...[
                    DropdownButtonFormField<String>(
                      key: ValueKey((_stockRows.length, _batch, location)),
                      initialValue: _batch,
                      isExpanded: true,
                      items: _stockRows
                          .where(
                            (r) =>
                                r['stock_location_id'] == location &&
                                r['status'] == 'active',
                          )
                          .map(
                            (r) => DropdownMenuItem(
                              value: r['id'] as String,
                              child: Text(
                                '${r["batch_number"]} · ${r["available_quantity"]}',
                              ),
                            ),
                          )
                          .toList(),
                      onChanged: enabled
                          ? (id) => setState(() => _batch = id)
                          : null,
                      decoration: InputDecoration(
                        labelText: t('Source batch', 'بچ مبدا', 'د سرچینې بچ'),
                      ),
                    ),
                    DropdownButtonFormField<String>(
                      key: ValueKey((_destination, location)),
                      initialValue: _destination,
                      isExpanded: true,
                      items: scope.locations.entries
                          .where((e) => e.key != location)
                          .map(
                            (e) => DropdownMenuItem(
                              value: e.key,
                              child: Text(
                                '${scope.branches[e.value.branchId]} · ${e.value.name}',
                              ),
                            ),
                          )
                          .toList(),
                      onChanged: enabled
                          ? (id) => setState(() => _destination = id)
                          : null,
                      decoration: InputDecoration(
                        labelText: t('Destination', 'مقصد', 'موخه'),
                      ),
                    ),
                    OutlinedButton(
                      onPressed:
                          enabled &&
                              !_pendingCommand &&
                              _batch != null &&
                              _destination != null
                          ? () => _transfer(null, null, {
                              'source_location_id': location,
                              'destination_location_id': _destination,
                              'lines': [
                                {
                                  'source_batch_id': _batch,
                                  'quantity': _receiptQty.text,
                                },
                              ],
                            })
                          : null,
                      child: Text(
                        t(
                          'Request transfer',
                          'درخواست انتقال',
                          'د لېږد غوښتنه',
                        ),
                      ),
                    ),
                  ],
                  for (final row in _transferRows)
                    Card(
                      child: Padding(
                        padding: const EdgeInsets.all(12),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(
                              '${row["status"]} · ${row["id"]}',
                              overflow: TextOverflow.ellipsis,
                            ),
                            if (scope
                                .locationsFor(branch)
                                .contains(row['source_location_id']))
                              Wrap(
                                spacing: 8,
                                children: [
                                  for (final action in [
                                    'approve',
                                    'cancel',
                                    'dispatch',
                                  ])
                                    if (scope.permissions.contains(
                                          'transfers.${action == "cancel" ? "approve" : action}',
                                        ) &&
                                        (action == 'dispatch'
                                            ? row['status'] == 'approved'
                                            : action == 'cancel'
                                            ? [
                                                'requested',
                                                'approved',
                                              ].contains(row['status'])
                                            : row['status'] == 'requested'))
                                      OutlinedButton(
                                        onPressed: enabled && !_pendingCommand
                                            ? () => _transfer(
                                                row['id'] as String,
                                                action,
                                                {},
                                              )
                                            : null,
                                        child: Text(action),
                                      ),
                                ],
                              ),
                            if (scope.permissions.contains(
                                  'transfers.receive',
                                ) &&
                                scope
                                    .locationsFor(branch)
                                    .contains(row['destination_location_id']) &&
                                [
                                  'in_transit',
                                  'partially_received',
                                ].contains(row['status']))
                              for (final line
                                  in (row['lines'] as List? ?? const [])
                                      .whereType<Map<String, dynamic>>())
                                ListTile(
                                  title: Text(
                                    '${line["in_transit_quantity"]} remaining',
                                  ),
                                  trailing: OutlinedButton(
                                    onPressed: enabled && !_pendingCommand
                                        ? () => _transfer(
                                            row['id'] as String,
                                            'receive',
                                            {
                                              'lines': [
                                                {
                                                  'line_id': line['id'],
                                                  'quantity': _receiptQty.text,
                                                },
                                              ],
                                            },
                                          )
                                        : null,
                                    child: Text(
                                      t('Receive', 'دریافت', 'ترلاسه کړئ'),
                                    ),
                                  ),
                                ),
                          ],
                        ),
                      ),
                    ),
                ],
              ],
            ],
          ],
        ),
      ),
    );
  }
}
