import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/network/online_checkout_recovery.dart';
import 'package:businessos_pharmacy/core/network/online_mobile_client.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/features/online/presentation/online_read_workspace.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:uuid/uuid.dart';

/// Initial server-only POS workspace. No local pharmacy database provider,
/// hybrid shell, foreground sync or offline transaction writer is mounted.
class OnlinePosWorkspace extends ConsumerStatefulWidget {
  const OnlinePosWorkspace({
    required this.registration,
    required this.onLock,
    super.key,
  });

  final MobileRegistration registration;
  final VoidCallback onLock;

  @override
  ConsumerState<OnlinePosWorkspace> createState() => _OnlinePosWorkspaceState();
}

class _OnlinePosWorkspaceState extends ConsumerState<OnlinePosWorkspace> {
  final _search = TextEditingController();
  final _total = TextEditingController();
  final _credit = TextEditingController();
  final _customerSearch = TextEditingController();
  final _prescription = TextEditingController();
  final _prescriber = TextEditingController();
  final _prescriptionDate = TextEditingController();
  List<Map<String, dynamic>> _customers = [];
  Map<String, dynamic>? _customer;
  bool _creditEnabled = false;
  bool _prescriptionAllowed = false;
  bool _reviewed = false;
  final _cart = <String, Map<String, dynamic>>{};
  final _http = http.Client();
  Map<String, dynamic>? _scope;
  List<Map<String, dynamic>> _items = [];
  Map<String, dynamic>? _location;
  OnlineCheckoutIntent? _pending;
  Map<String, dynamic>? _receipt;
  String? _error;
  bool _busy = false;
  bool _ready = false;
  bool _cancelled = false;

  String t(String en, String fa, String ps) => failureText(context, en, fa, ps);

  @override
  void initState() {
    super.initState();
    _initialize();
  }

  @override
  void dispose() {
    _http.close();
    _search.dispose();
    _total.dispose();
    _credit.dispose();
    _customerSearch.dispose();
    _prescription.dispose();
    _prescriber.dispose();
    _prescriptionDate.dispose();
    super.dispose();
  }

  Future<OnlineMobileClient> _client() async {
    final store = ref.read(secureStoreProvider);
    final repo = ref.read(mobileRegistrationRepositoryProvider);
    final current = await repo.load();
    final original = widget.registration;
    if (current == null ||
        current.tenantId != original.tenantId ||
        current.userId != original.userId ||
        current.activationId != original.activationId ||
        current.deviceId != original.deviceId) {
      throw const FormatException('Registration changed.');
    }
    final protocol = ReleasedMobileProtocol(store: store);
    if (!await protocol.isOnlineOnlyCredential(current)) {
      throw const FormatException('Online-only credential required.');
    }
    var active = current;
    if (current.accessExpired) {
      active = await protocol.refresh(
        _http,
        current,
        const Duration(seconds: 20),
      );
      if (!await repo.replaceIfCurrent(current, active)) {
        throw const FormatException('Registration changed.');
      }
    }
    await protocol.verifyOnlineRegistration(active);
    return OnlineMobileClient(
      registration: active,
      protocol: protocol,
      client: _http,
    );
  }

  OnlineCheckoutRecovery _journal() => OnlineCheckoutRecovery(
    ref.read(secureStoreProvider),
    widget.registration,
  );

  String get _revision => _scope!['revision'] as String;

  Future<void> _run(Future<void> Function() task) async {
    if (_busy || !mounted) return;
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await task();
    } on Object catch (error) {
      reportAppFailure(FailureArea.checkout, error);
      if (mounted) {
        setState(
          () => _error = _pending == null
              ? failureMessage(context, classifyFailure(error))
              : t(
                  'Checkout is unconfirmed. Recover or retry the original request only.',
                  'فروش تأیید نشده است. فقط درخواست اصلی را بازیابی یا تکرار کنید.',
                  'پلور تایید نه شو. یوازې اصلي غوښتنه بېرته ترلاسه یا تکرار کړئ.',
                ),
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _initialize() => _run(() async {
    // Storage must be readable before any new checkout can be attempted.
    setState(() => _ready = false);
    final pending = await _journal().load();
    if (!mounted) return;
    setState(() {
      _pending = pending;
      _receipt = null;
      _cancelled = false;
      _ready = false;
    });
    final client = await _client();
    final scope = await client.scope();
    final locations = (scope['locations'] as List).cast<Map<String, dynamic>>();
    if (!mounted) return;
    setState(() {
      _scope = scope;
      final selected = _location?['id'];
      final matching = locations.where((row) => row['id'] == selected);
      _location = matching.isNotEmpty
          ? matching.first
          : locations.length == 1
          ? locations.single
          : null;
      if (selected != _location?['id'] && pending == null) {
        _cart.clear();
        _items.clear();
        _customer = null;
        _customers.clear();
        _total.clear();
        _credit.clear();
        _reviewed = false;
      }
      _ready = true;
    });
  });

  Future<void> _find() => _run(() async {
    final location = _location!;
    final client = await _client();
    final result = await client.catalog(
      branch: location['branch_id'] as String,
      location: location['id'] as String,
      revision: _revision,
      search: _search.text.trim(),
    );
    if (!mounted) return;
    setState(() {
      _items = (result['items'] as List).cast<Map<String, dynamic>>();
      _prescriptionAllowed = result['prescription_review_allowed'] == true;
    });
  });

  Future<void> _findCustomers() => _run(() async {
    final location = _location!;
    final client = await _client();
    final result = await client.catalog(
      branch: location['branch_id'] as String,
      location: location['id'] as String,
      revision: _revision,
      search: _customerSearch.text.trim(),
      customers: true,
    );
    if (!mounted) return;
    setState(() {
      _customers = (result['customers'] as List).cast<Map<String, dynamic>>();
      _creditEnabled = result['credit_enabled'] == true;
    });
  });

  bool get _hasPrescription =>
      _cart.values.any((item) => item['prescription_required'] == true);

  void _add(Map<String, dynamic> item) {
    final id = item['id'] as String;
    final prior = _cart[id];
    final quantity =
        FixedDecimal.parse(prior?['quantity'] as String? ?? '0') +
        FixedDecimal.parse('1');
    setState(() {
      _cart[id] = {...item, 'quantity': quantity.compact};
      _total.clear();
      _reviewed = false;
    });
  }

  Future<void> _submit() => _run(() async {
    if (!_ready || _pending != null || _location == null || _cart.isEmpty) {
      return;
    }
    final total = FixedDecimal.parse(_total.text);
    if (!total.isPositive) throw const FormatException('Invalid total.');
    final credit = _credit.text.trim().isEmpty
        ? FixedDecimal.zero
        : FixedDecimal.parse(_credit.text);
    final cash = total - credit;
    if (credit.isNegative ||
        cash.isNegative ||
        (credit.isPositive && (!_creditEnabled || _customer == null))) {
      throw const FormatException('Invalid credit or customer.');
    }
    if (_hasPrescription &&
        (!_prescriptionAllowed ||
            !_reviewed ||
            _prescription.text.trim().isEmpty ||
            _prescriber.text.trim().isEmpty ||
            !RegExp(r'^\d{4}-\d{2}-\d{2}$')
                .hasMatch(_prescriptionDate.text.trim()))) {
      throw const FormatException('Prescription review required.');
    }
    final client = await _client();
    if (!mounted) return;
    final intent = OnlineCheckoutIntent({
      'branch_id': _location!['branch_id'],
      'stock_location_id': _location!['id'],
      'idempotency_key': const Uuid().v4(),
      'expected_checkout_total': total.toString(),
      if (_customer != null) 'customer_id': _customer!['id'],
      if (_hasPrescription) ...{
        'prescription_reference': _prescription.text.trim(),
        'prescriber_name': _prescriber.text.trim(),
        'prescription_date': _prescriptionDate.text.trim(),
        'prescription_reviewed': true,
      },
      'lines': [
        for (final item in _cart.values)
          {'medicine_id': item['id'], 'quantity': item['quantity']},
      ],
      'payments': [
        if (cash.isPositive) {'method': 'cash', 'amount': cash.toString()},
        if (credit.isPositive)
          {'method': 'credit', 'amount': credit.toString()},
      ],
    });
    setState(() => _pending = intent);
    final receipt = await _journal().submit(client, intent, _revision);
    if (mounted) setState(() => _receipt = receipt);
  });

  Future<void> _recover({bool retry = false}) => _run(() async {
    final intent = _pending!;
    final client = await _client();
    if (!mounted) return;
    final result = retry
        ? await _journal().submit(client, intent, _revision)
        : await _journal().recover(client, _revision);
    if (!mounted) return;
    setState(() {
      if (result['status'] == 'unconfirmed') {
        _error = t(
          'No confirmed receipt yet. Do not create another sale.',
          'رسید تأییدشده هنوز موجود نیست. فروش دیگری ثبت نکنید.',
          'تایید شوی رسید نشته. بل پلور مه ثبتوئ.',
        );
      } else if (result['status'] == 'cancelled') {
        _cancelled = true;
      } else {
        _receipt = result;
      }
    });
  });

  Future<void> _cancelCheckout() async {
    if (_busy || _pending == null) return;
    final confirm = await showDialog<bool>(
      context: context,
      builder: (dialog) => AlertDialog(
        title: Text(
          t(
            'Cancel original checkout?',
            'لغو فروش اصلی؟',
            'اصلي پلور لغوه کړئ؟',
          ),
        ),
        content: Text(
          t(
            'The server will either confirm cancellation or return the already completed sale. A completed sale cannot be cancelled here.',
            'سرور لغو را تأیید می‌کند یا فروش ثبت‌شده را بازمی‌گرداند. فروش تکمیل‌شده اینجا لغو نمی‌شود.',
            'سرور لغوه کېدل تاییدوي یا بشپړ شوی پلور راګرځوي. بشپړ شوی پلور دلته نه لغوه کېږي.',
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialog, false),
            child: Text(t('Back', 'برگشت', 'بېرته')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialog, true),
            child: Text(
              t('Request cancellation', 'درخواست لغو', 'د لغوه کولو غوښتنه'),
            ),
          ),
        ],
      ),
    );
    if (!mounted || confirm != true) return;
    await _run(() async {
      final client = await _client();
      if (!mounted) return;
      final result = await _journal().cancel(client, _revision);
      if (!mounted) return;
      setState(() {
        if (result['status'] == 'cancelled') {
          _cancelled = true;
        } else {
          _receipt = result;
        }
      });
    });
  }

  Future<void> _acknowledgeCancellation() => _run(() async {
    final client = await _client();
    if (!mounted) return;
    await _journal().acknowledgeCancellation(client, _revision);
    if (!mounted) return;
    setState(() {
      final sameLocation =
          _pending?.locationId == _location?['id'] &&
          _pending?.branchId == _location?['branch_id'];
      if (!sameLocation) {
        _cart.clear();
        _items.clear();
        _customers.clear();
        _customer = null;
      }
      _cancelled = false;
      _pending = null;
      _receipt = null;
      // Keep the cart for correction only in this same authorized location.
      _total.clear();
      _credit.clear();
      _reviewed = false;
    });
  });

  Future<void> _acknowledge() => _run(() async {
    final client = await _client();
    if (!mounted) return;
    await _journal().acknowledge(
      client,
      _revision,
      _receipt!['sale_id'] as String,
    );
    if (!mounted) return;
    setState(() {
      _pending = null;
      _receipt = null;
      _cart.clear();
      _items.clear();
      _total.clear();
      _search.clear();
      _credit.clear();
      _customerSearch.clear();
      _customer = null;
      _customers.clear();
      _prescription.clear();
      _prescriber.clear();
      _prescriptionDate.clear();
      _reviewed = false;
    });
  });

  @override
  Widget build(BuildContext context) {
    final locations = (_scope?['locations'] as List? ?? [])
        .cast<Map<String, dynamic>>();
    final locked = _busy || !_ready || _pending != null;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          t('POS · Online Only', 'فروش · فقط آنلاین', 'پلور · یوازې انلاین'),
        ),
        actions: [
          IconButton(
            tooltip: t('Diagnostics', 'عیب‌یابی', 'ستونزې موندنه'),
            onPressed: () => Navigator.of(context).push<void>(
              MaterialPageRoute(builder: (_) => const AppDiagnosticsView()),
            ),
            icon: const Icon(Icons.bug_report_outlined),
          ),
          IconButton(
            tooltip: t('Lock', 'قفل', 'قلف'),
            onPressed: _busy ? null : widget.onLock,
            icon: const Icon(Icons.lock_outline),
          ),
        ],
      ),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(16),
          children: [
            if (_busy) const LinearProgressIndicator(),
            if (_error != null) Text(_error!),
            if (!_ready)
              OutlinedButton(
                onPressed: _busy ? null : _initialize,
                child: Text(t('Reconnect', 'اتصال دوباره', 'بیا نښلول')),
              )
            else if (_pending != null) ...[
              Text(
                t(
                  'Retained checkout',
                  'فروش در انتظار تأیید',
                  'د تایید په تمه پلور',
                ),
              ),
              Text(_pending!.key),
              TextButton(
                onPressed: _busy ? null : _initialize,
                child: Text(
                  t('Refresh access', 'تازه‌سازی دسترسی', 'لاسرسی تازه کړئ'),
                ),
              ),
              if (_cancelled) ...[
                Text(
                  t(
                    'Cancellation confirmed by server',
                    'لغو توسط سرور تأیید شد',
                    'سرور لغوه کېدل تایید کړل',
                  ),
                ),
                FilledButton(
                  onPressed: _busy ? null : _acknowledgeCancellation,
                  child: Text(
                    t(
                      'Acknowledge cancellation',
                      'تأیید لغو',
                      'لغوه کېدل ومنئ',
                    ),
                  ),
                ),
              ] else if (_receipt != null) ...[
                Text(t('Sale confirmed', 'فروش تأیید شد', 'پلور تایید شو')),
                Text('${_receipt!['sale_number']} · ${_receipt!['total']} AFN'),
                for (final line in (_receipt!['lines'] as List? ?? []).whereType<Map<String, dynamic>>())
                  Text('${line['description']} × ${line['quantity']}'),
                FilledButton(
                  onPressed: _busy ? null : _acknowledge,
                  child: Text(
                    t('Acknowledge receipt', 'تأیید رسید', 'رسید تایید کړئ'),
                  ),
                ),
              ] else ...[
                FilledButton(
                  onPressed: _busy ? null : () => _recover(),
                  child: Text(
                    t('Recover receipt', 'بازیابی رسید', 'رسید ترلاسه کړئ'),
                  ),
                ),
                OutlinedButton(
                  onPressed: _busy ? null : () => _recover(retry: true),
                  child: Text(
                    t(
                      'Retry exact checkout',
                      'تکرار فروش اصلی',
                      'اصلي پلور تکرار کړئ',
                    ),
                  ),
                ),
                OutlinedButton(
                  onPressed: _busy ? null : _cancelCheckout,
                  child: Text(
                    t(
                      'Request cancellation',
                      'درخواست لغو',
                      'د لغوه کولو غوښتنه',
                    ),
                  ),
                ),
              ],
            ] else ...[
              Text(
                t(
                  'Select stock location',
                  'انتخاب محل موجودی',
                  'د زېرمې ځای وټاکئ',
                ),
              ),
              for (final location in locations)
                ChoiceChip(
                  label: Text(location['name'].toString()),
                  selected: _location?['id'] == location['id'],
                  onSelected: locked || _cart.isNotEmpty
                      ? null
                      : (_) => setState(() {
                          _location = location;
                          _items.clear();
                          _customers.clear();
                          _customer = null;
                          _creditEnabled = false;
                          _credit.clear();
                          _prescriptionAllowed = false;
                        }),
                ),
              OutlinedButton(
                onPressed: locked || _location == null
                    ? null
                    : () => Navigator.of(context).push<void>(
                        MaterialPageRoute(
                          builder: (_) => OnlineReadWorkspace(
                            connect: _client,
                            branch: _location!['branch_id'] as String,
                            location: _location!['id'] as String,
                            revision: _revision,
                            permissions: (_scope!['permissions'] as List)
                                .cast<String>()
                                .toSet(),
                          ),
                        ),
                      ),
                child: Text(
                  t(
                    'Inventory, purchases and reports',
                    'موجودی، خرید و گزارش‌ها',
                    'زېرمه، پېرود او راپورونه',
                  ),
                ),
              ),
              TextField(
                controller: _search,
                enabled: !locked && _location != null,
                decoration: InputDecoration(
                  labelText: t('Search medicines', 'جستجوی دوا', 'درمل ولټوئ'),
                ),
                onSubmitted: (_) {
                  if (!locked && _location != null) _find();
                },
              ),
              OutlinedButton(
                onPressed: locked || _location == null ? null : _find,
                child: Text(t('Search', 'جستجو', 'لټون')),
              ),
              for (final item in _items)
                ListTile(
                  title: Text(item['name'].toString()),
                  subtitle: Text(
                    '${item['price_min']}–${item['price_max']} AFN',
                  ),
                  trailing: IconButton(
                    onPressed:
                        locked ||
                            (item['prescription_required'] == true &&
                                !_prescriptionAllowed)
                        ? null
                        : () => _add(item),
                    icon: const Icon(Icons.add),
                  ),
                ),
              const Divider(),
              for (final item in _cart.values)
                ListTile(
                  title: Text(item['name'].toString()),
                  subtitle: Text('× ${item['quantity']}'),
                  trailing: IconButton(
                    onPressed: locked
                        ? null
                        : () => setState(() {
                            _cart.remove(item['id']);
                            _total.clear();
                            _reviewed = false;
                          }),
                    icon: const Icon(Icons.delete_outline),
                  ),
                ),
              TextField(
                controller: _customerSearch,
                enabled: !locked && _location != null,
                decoration: InputDecoration(
                  labelText: t(
                    'Search customer',
                    'جستجوی مشتری',
                    'پېرودونکی ولټوئ',
                  ),
                ),
              ),
              OutlinedButton(
                onPressed: locked || _location == null ? null : _findCustomers,
                child: Text(
                  t('Find customer', 'یافتن مشتری', 'پېرودونکی پیدا کړئ'),
                ),
              ),
              for (final customer in _customers)
                ChoiceChip(
                  label: Text(customer['name'].toString()),
                  selected: _customer?['id'] == customer['id'],
                  onSelected: locked
                      ? null
                      : (selected) => setState(() {
                          _customer = selected ? customer : null;
                          _credit.clear();
                        }),
                ),
              if (_creditEnabled && _customer != null)
                TextField(
                  controller: _credit,
                  enabled: !locked,
                  keyboardType: const TextInputType.numberWithOptions(
                    decimal: true,
                  ),
                  decoration: InputDecoration(
                    labelText: t(
                      'Credit amount (AFN)',
                      'مبلغ قرض (افغانی)',
                      'د پور اندازه (افغانۍ)',
                    ),
                  ),
                ),
              if (_hasPrescription) ...[
                TextField(
                  controller: _prescription,
                  enabled: !locked,
                  decoration: InputDecoration(
                    labelText: t(
                      'Prescription reference',
                      'شماره نسخه',
                      'د نسخې شمېره',
                    ),
                  ),
                ),
                TextField(
                  controller: _prescriber,
                  enabled: !locked,
                  decoration: InputDecoration(
                    labelText: t('Prescriber', 'نام پزشک', 'د ډاکټر نوم'),
                  ),
                ),
                TextField(
                  controller: _prescriptionDate,
                  enabled: !locked,
                  decoration: const InputDecoration(labelText: 'YYYY-MM-DD'),
                ),
                CheckboxListTile(
                  value: _reviewed,
                  onChanged: locked || !_prescriptionAllowed
                      ? null
                      : (value) => setState(() => _reviewed = value == true),
                  title: Text(
                    t(
                      'I reviewed the prescription',
                      'نسخه را بررسی کردم',
                      'نسخه مې وکتله',
                    ),
                  ),
                ),
              ],
              TextField(
                controller: _total,
                enabled: !locked && _cart.isNotEmpty,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: InputDecoration(
                  labelText: t(
                    'Confirmed total (AFN)',
                    'مبلغ کل تأییدشده (افغانی)',
                    'تایید شوی ټول مبلغ (افغانۍ)',
                  ),
                ),
              ),
              FilledButton(
                onPressed: locked || _cart.isEmpty ? null : _submit,
                child: Text(t('Complete sale', 'تکمیل فروش', 'پلور بشپړ کړئ')),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
