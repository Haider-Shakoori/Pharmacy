import 'dart:async';

import 'package:businessos_pharmacy/core/branches/branch_command_policy.dart';
import 'package:businessos_pharmacy/core/branches/branch_stream_policy.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command_journal.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_read_workspace.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';

class BranchTransactionsScreen extends StatefulWidget {
  const BranchTransactionsScreen({
    required this.branch,
    required this.location,
    required this.grants,
    required this.reads,
    required this.commands,
    super.key,
  });
  final String branch, location;
  final MobileBranchGrantStore grants;
  final MobileBranchReadWorkspace reads;
  final MobileBranchCommandJournal commands;
  @override
  State<BranchTransactionsScreen> createState() => _BranchTransactionsState();
}

class _BranchTransactionsState extends State<BranchTransactionsScreen>
    with WidgetsBindingObserver {
  static const _actions = <String, (String, String, String, String)>{
    'approve_closing': (
      'mobile.branch.closing.transition',
      'Approve daily closing',
      'تأیید حساب روزانه',
      'ورځنی حساب منظورول',
    ),
    'reopen': (
      'mobile.branch.closing.transition',
      'Reopen daily closing',
      'بازگشایی حساب روزانه',
      'ورځنی حساب بیا پرانیستل',
    ),
    'reverse_customer': (
      'mobile.branch.payment.reverse',
      'Reverse customer payment',
      'برگشت پرداخت مشتری',
      'د پېرودونکي تادیه بېرته ګرځول',
    ),
    'reverse_supplier': (
      'mobile.branch.payment.reverse',
      'Reverse supplier payment',
      'برگشت پرداخت عرضه‌کننده',
      'د عرضه کوونکي تادیه بېرته ګرځول',
    ),
    'sale': (
      'sale.completed',
      'Sale for server confirmation',
      'فروش برای تأیید سرور',
      'د سرور د تایید لپاره پلور',
    ),
    'order': (
      'mobile.branch.purchase.create',
      'Create purchase order',
      'ایجاد سفارش خرید',
      'د پېرود امر جوړول',
    ),
    'submit': (
      'mobile.branch.purchase.transition',
      'Submit purchase order',
      'ارسال سفارش خرید',
      'د پېرود امر سپارل',
    ),
    'approve': (
      'mobile.branch.purchase.transition',
      'Approve purchase order',
      'تأیید سفارش خرید',
      'د پېرود امر منظورول',
    ),
    'cancel': (
      'mobile.branch.purchase.transition',
      'Cancel purchase order',
      'لغو سفارش خرید',
      'د پېرود امر لغوه کول',
    ),
    'capture': (
      'mobile.branch.receipt.capture',
      'Receive purchase items',
      'دریافت اقلام خرید',
      'د پېرود توکي ترلاسه کول',
    ),
    'post': (
      'mobile.branch.receipt.post',
      'Post goods receipt',
      'ثبت رسید در موجودی',
      'د توکو رسید ثبتول',
    ),
    'invoice': (
      'mobile.branch.purchase.invoice',
      'Record supplier invoice',
      'ثبت صورت‌حساب عرضه‌کننده',
      'د عرضه کوونکي بل ثبتول',
    ),
    'adjust': (
      'mobile.branch.inventory.adjust',
      'Adjust stock count',
      'اصلاح شمارش موجودی',
      'د ذخیرې شمېر سمول',
    ),
    'return': (
      'mobile.branch.sale.return',
      'Return sale items',
      'مرجوعی اقلام فروش',
      'پلورل شوي توکي بېرته اخیستل',
    ),
    'customer': (
      'mobile.customer.payment',
      'Receive customer payment',
      'دریافت پرداخت مشتری',
      'د پېرودونکي پیسې ترلاسه کول',
    ),
    'supplier': (
      'mobile.supplier.payment',
      'Pay supplier invoice',
      'پرداخت صورت‌حساب عرضه‌کننده',
      'د عرضه کوونکي بل ورکول',
    ),
    'credit': (
      'mobile.supplier.credit_note',
      'Return stock to supplier',
      'مرجوعی موجودی به عرضه‌کننده',
      'عرضه کوونکي ته ذخیره بېرته ورکول',
    ),
    'writeoff': (
      'mobile.inventory.write_off',
      'Write off expired batch',
      'حذف بچ منقضی از موجودی',
      'د تېرمهاله بچ ایستل',
    ),
    'open': (
      'mobile.cashier.shift',
      'Open cashier shift',
      'آغاز نوبت صندوق',
      'د صندوق نوبت پیلول',
    ),
    'close': (
      'mobile.cashier.shift',
      'Close cashier shift',
      'بستن نوبت صندوق',
      'د صندوق نوبت تړل',
    ),
    'finalize': (
      'mobile.cashier.shift',
      'Finalize daily closing',
      'نهایی‌سازی حساب روزانه',
      'د ورځني حساب وروستی کول',
    ),
  };
  final _records = <String, List<Map<String, dynamic>>>{};
  final _selected = <String, Map<String, dynamic>>{};
  final _fields = <String, TextEditingController>{};
  final _lines = <Map<String, dynamic>>[];
  Set<String> _permissions = {};
  String? _action, _message;
  Map<String, dynamic>? _pending;
  bool _busy = false;
  Timer? _authorityTimer;
  bool _checkingAuthority = false;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  TextEditingController field(String name, [String value = '']) =>
      _fields.putIfAbsent(name, () => TextEditingController(text: value));
  String value(String name) => field(name).text.trim();
  String get _today => DateTime.now().toIso8601String().substring(0, 10);

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _authorityTimer = Timer.periodic(
      const Duration(seconds: 1),
      (_) => unawaited(_checkAuthority()),
    );
    WidgetsBinding.instance.addPostFrameCallback((_) => _load(false));
  }

  Future<void> _checkAuthority() async {
    if (_checkingAuthority || _busy || !mounted) return;
    _checkingAuthority = true;
    try {
      final grant = await widget.grants.authorize();
      if (!grant.scope.locationsFor(widget.branch).contains(widget.location)) {
        throw StateError('revoked');
      }
    } on Object {
      if (mounted) {
        setState(() {
          _records.clear();
          _selected.clear();
          _permissions = {};
          _lines.clear();
          _action = null;
        });
      }
    } finally {
      _checkingAuthority = false;
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      unawaited(_checkAuthority());
    } else {
      setState(() {
        _records.clear();
        _selected.clear();
        _lines.clear();
      });
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _authorityTimer?.cancel();
    for (final controller in _fields.values) {
      controller.dispose();
    }
    super.dispose();
  }

  Future<void> _run(Future<void> Function() work) async {
    if (_busy) return;
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      await widget.grants.authorize();
      await work();
      final grant = await widget.grants.authorize();
      if (!grant.scope.branches.containsKey(widget.branch)) {
        throw StateError('revoked');
      }
    } on Object {
      // Never render cached data after authority failure. Requests remain in
      // secure storage, including those whose server response was interrupted.
      try {
        await widget.grants.authorize();
      } on Object {
        _records.clear();
        _selected.clear();
        _permissions = {};
        _lines.clear();
      }
      if (mounted) {
        _message = t(
          'Could not finish. Check access and connection, refresh records, then retry the original request.',
          'عملیات کامل نشد. دسترسی و اتصال را بررسی، اطلاعات را تازه و درخواست اصلی را دوباره ارسال کنید.',
          'کار بشپړ نه شو. لاسرسی او اړیکه وګورئ، معلومات تازه او اصلي غوښتنه بیا هڅه کړئ.',
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _load(bool online) => _run(() async {
    final grant = await widget.grants.authorize();
    final loaded = <String, List<Map<String, dynamic>>>{};
    for (final stream in [
      'medicines',
      'customers',
      'suppliers',
      'sales',
      'purchase_orders',
      'goods_receipts',
      'purchase_invoices',
      'inventory',
      'cashier_shifts',
      'daily_closings',
      'customer_settlements',
      'supplier_payments',
    ]) {
      if (!BranchStreamPolicy.allowed(stream, grant.scope.permissions)) {
        continue;
      }
      if (online) await widget.reads.refreshAll(widget.branch, stream);
      loaded[stream] = await widget.reads.rows(widget.branch, stream);
    }
    final pending = await widget.commands.pending();
    if (!mounted) return;
    setState(() {
      _permissions = grant.scope.permissions;
      _records
        ..clear()
        ..addAll(loaded);
      _selected.clear();
      _lines.clear();
      _pending = pending;
    });
  });

  String _label(Map<String, dynamic> row) =>
      '${row['sale_number'] ?? row['number'] ?? row['receipt_number'] ?? row['invoice_number'] ?? row['payment_number'] ?? row['brand_name'] ?? row['name'] ?? row['batch_number'] ?? row['business_date'] ?? row['paid_at'] ?? ''}'
      '${row['grand_total'] == null ? '' : ' · ${row['grand_total']} AFN'}';

  Widget _pick(
    String name,
    String stream,
    String en,
    String fa,
    String ps, {
    List<Map<String, dynamic>>? rows,
  }) {
    final options = (rows ?? _records[stream] ?? [])
        .where(
          (row) =>
              BranchStreamPolicy.shared.contains(stream) ||
              row['stock_location_id'] == null ||
              row['stock_location_id'] == widget.location,
        )
        .toList();
    return DropdownButtonFormField<String>(
      key: ValueKey((_action, name, _selected[name]?['id'], options.length)),
      initialValue: _selected[name]?['id'] as String?,
      isExpanded: true,
      decoration: InputDecoration(labelText: t(en, fa, ps)),
      items: options
          .map(
            (row) => DropdownMenuItem(
              value: row['id'] as String,
              child: Text(_label(row), overflow: TextOverflow.ellipsis),
            ),
          )
          .toList(),
      onChanged: _busy
          ? null
          : (id) => setState(() {
              _selected[name] = options.firstWhere((row) => row['id'] == id);
              if (name == 'order' || name == 'sale') {
                _selected.remove('line');
                _lines.clear();
              }
            }),
    );
  }

  Widget _input(
    String name,
    String en,
    String fa,
    String ps, {
    String initial = '',
    bool numeric = false,
  }) => TextField(
    controller: field(name, initial),
    enabled: !_busy,
    keyboardType: numeric
        ? const TextInputType.numberWithOptions(decimal: true, signed: true)
        : TextInputType.text,
    decoration: InputDecoration(labelText: t(en, fa, ps)),
  );

  Map<String, dynamic> selected(String key) =>
      _selected[key] ?? (throw const FormatException('Selection required'));
  String decimal(String name, {bool positive = false}) {
    final text = value(name);
    if (!RegExp(r'^-?\d{1,12}(?:\.\d{1,4})?$').hasMatch(text) ||
        positive && !FixedDecimal.parse(text).isPositive) {
      throw const FormatException('Invalid amount');
    }
    return text;
  }

  void _addLine() {
    try {
      final action = _action;
      final line = action == 'sale'
          ? <String, dynamic>{
              'medicine_id': selected('medicine')['id'],
              'quantity': decimal('qty', positive: true),
              'unit_price': decimal('price'),
            }
          : action == 'order'
          ? <String, dynamic>{
              'medicine_id': selected('medicine')['id'],
              'ordered_quantity': decimal('qty', positive: true),
              'unit_cost': decimal('cost'),
            }
          : action == 'capture'
          ? <String, dynamic>{
              'purchase_order_line_id': selected('line')['id'],
              'received_quantity': decimal('qty', positive: true),
              'unit_cost': decimal('cost'),
              'sale_price': decimal('price'),
              'batch_number': value('batch'),
              if (value('expiry').isNotEmpty) 'expires_at': value('expiry'),
            }
          : <String, dynamic>{
              'sale_line_id': selected('line')['id'],
              'quantity': decimal('qty', positive: true),
            };
      final idKey = action == 'order' || action == 'sale'
          ? 'medicine_id'
          : action == 'capture'
          ? 'purchase_order_line_id'
          : 'sale_line_id';
      if (_lines.any((row) => row[idKey] == line[idKey])) {
        throw const FormatException('Duplicate line');
      }
      setState(() => _lines.add(line));
    } on Object {
      setState(
        () => _message = t(
          'Select an item and enter valid amounts; add each item once.',
          'قلم را انتخاب و مقدار معتبر وارد کنید؛ هر قلم را یک‌بار اضافه کنید.',
          'توکی وټاکئ او سم مقدار ولیکئ؛ هر توکی یو ځل ورزیات کړئ.',
        ),
      );
    }
  }

  Future<void> _queue() => _run(() async {
    final action = _action!;
    final type = _actions[action]!.$1;
    final date = value('date');
    final batch = _selected['batch'];
    final invoice = _selected['invoice'];
    final sale = _selected['sale'];
    final payload = <String, dynamic>{'business_date': date};
    switch (action) {
      case 'approve_closing' || 'reopen':
        payload.addAll({
          'closing_id': selected('closing')['id'],
          'operation': action == 'reopen' ? 'reopen' : 'approve',
          'reason': value('reason'),
        });
      case 'reverse_customer' || 'reverse_supplier':
        final payment = selected('payment');
        payload.addAll({
          'kind': action == 'reverse_customer' ? 'customer' : 'supplier',
          'payment_id': payment['id'],
          'party_id':
              payment[action == 'reverse_customer'
                  ? 'customer_id'
                  : 'supplier_id'],
          'reason': value('reason'),
        });
      case 'sale':
        var total = FixedDecimal.zero;
        for (final line in _lines) {
          total += FixedDecimal.parse(line['quantity'] as String)
              .multiply(FixedDecimal.parse(line['unit_price'] as String));
        }
        final paid = FixedDecimal.parse(decimal('amount'));
        if (paid.isNegative || paid.compareTo(total) > 0) {
          throw const FormatException('Invalid payment');
        }
        final credit = total - paid;
        payload.addAll({
          'lines': List.of(_lines),
          'customer_id': selected('customer')['id'],
          'prescription_reference': value('prescription'),
          'payments': [
            if (paid.isPositive)
              {
                'method': value('method').isEmpty ? 'cash' : value('method'),
                'amount': paid.toString(),
              },
            if (credit.isPositive)
              {'method': 'credit', 'amount': credit.toString()},
          ],
        });
      case 'order':
        payload.addAll({
          'supplier_id': selected('supplier')['id'],
          'order_date': date,
          'currency': 'AFN',
          'lines': List.of(_lines),
        });
      case 'submit' || 'approve' || 'cancel':
        payload.addAll({
          'purchase_order_id': selected('order')['id'],
          'operation': action,
        });
      case 'capture':
        payload.addAll({
          'purchase_order_id': selected('order')['id'],
          'received_at': date,
          'lines': List.of(_lines),
        });
      case 'post':
        payload['goods_receipt_id'] = selected('receipt')['id'];
      case 'invoice':
        final receipt = selected('receipt');
        payload.addAll({
          'purchase_order_id': receipt['purchase_order_id'],
          'goods_receipt_id': receipt['id'],
          'invoice_date': date,
          'due_date': value('due'),
          'supplier_invoice_number': value('reference'),
        });
      case 'adjust':
        payload.addAll({
          'batch_id': selected('batch')['id'],
          'expected_quantity': batch!['available_quantity'],
          'quantity_delta': decimal('qty'),
          'reason_code': 'count_correction',
          'reason': value('reason'),
        });
      case 'writeoff':
        payload.addAll({
          'batch_id': selected('batch')['id'],
          'quantity': batch!['available_quantity'],
          'reason': value('reason'),
        });
      case 'return':
        payload.addAll({
          'sale_id': selected('sale')['id'],
          'expected_due': sale!['due_total'],
          'lines': List.of(_lines),
          'reason': value('reason'),
        });
      case 'customer' || 'supplier':
        final document = action == 'customer'
            ? selected('sale')
            : selected('invoice');
        payload.addAll({
          'invoice_id': document['id'],
          'party_id':
              document[action == 'customer' ? 'customer_id' : 'supplier_id'],
          'expected_balance':
              document[action == 'customer' ? 'due_total' : 'balance_due'],
          'amount': decimal('amount', positive: true),
          'currency': document['currency'],
          'method': value('method').isEmpty ? 'cash' : value('method'),
          'reference': value('reference'),
        });
      case 'credit':
        payload.addAll({
          'invoice_id': selected('invoice')['id'],
          'supplier_id': invoice!['supplier_id'],
          'batch_id': selected('batch')['id'],
          'expected_quantity': batch!['available_quantity'],
          'quantity': decimal('qty', positive: true),
          'expected_due': invoice['balance_due'],
          'expected_credit': decimal('amount', positive: true),
          'reason': value('reason'),
        });
      case 'open' || 'close' || 'finalize':
        payload.addAll({
          'operation': action,
          'cash': decimal('amount'),
          if (action == 'close') 'shift_id': selected('shift')['id'],
        });
    }
    await widget.commands.enqueue(
      widget.branch,
      widget.location,
      type,
      payload,
    );
    _pending = await widget.commands.pending();
    _lines.clear();
    _message = t(
      'Request saved. Synchronize to confirm posting.',
      'درخواست ذخیره شد. برای تأیید ثبت همگام‌سازی کنید.',
      'غوښتنه خوندي شوه. د ثبت تایید لپاره همغږي وکړئ.',
    );
  });

  @override
  Widget build(BuildContext context) {
    final options = _actions.entries
        .where(
          (entry) => BranchCommandPolicy.allowed(entry.value.$1, {
            'operation': entry.key,
          }, _permissions),
        )
        .toList();
    final action = _action;
    final lineRows =
        ((_selected[action == 'capture' ? 'order' : 'sale']?['lines']
                    as List?) ??
                [])
            .whereType<Map<String, dynamic>>()
            .map(
              (row) => {
                ...row,
                'name':
                    row['description'] ??
                    row['brand_name'] ??
                    row['medicine_name'] ??
                    t('Item', 'قلم', 'توکی'),
              },
            )
            .toList();
    return Scaffold(
      appBar: AppBar(
        title: Text(t('Branch transactions', 'معاملات شعبه', 'د څانګې معاملې')),
      ),
      body: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          if (_busy) const LinearProgressIndicator(),
          if (_message != null) Text(_message!),
          OutlinedButton(
            onPressed: _busy ? null : () => _load(true),
            child: Text(
              t(
                'Refresh authorized records',
                'تازه‌سازی اطلاعات مجاز',
                'اجازه لرونکي معلومات تازه کړئ',
              ),
            ),
          ),
          if (_pending != null) ...[
            Text(
              t(
                'An original request is retained. Retry it before creating another.',
                'درخواست اصلی نگهداری شده است. پیش از ایجاد درخواست دیگر آن را دوباره ارسال کنید.',
                'اصلي غوښتنه ساتل شوې. د بلې غوښتنې مخکې یې بیا هڅه وکړئ.',
              ),
            ),
            FilledButton(
              onPressed: _busy
                  ? null
                  : () => _run(() async {
                      final result = await widget.commands.retry();
                      _pending = await widget.commands.pending();
                      _selected.clear();
                      _records.clear();
                      _message = result?.accepted == true
                          ? t(
                              'Posted. Refresh records before the next transaction.',
                              'ثبت شد. پیش از معامله بعدی اطلاعات را تازه کنید.',
                              'ثبت شوه. د بلې معاملې مخکې معلومات تازه کړئ.',
                            )
                          : t(
                              'Rejected. Review current balances and permissions. The original request is retained.',
                              'رد شد. موجودی و مجوزها را بررسی کنید. درخواست اصلی محفوظ است.',
                              'رد شوه. بیلانس او اجازې وګورئ. اصلي غوښتنه ساتل شوې.',
                            );
                    }),
              child: Text(
                t(
                  'Retry original request',
                  'ارسال دوباره درخواست اصلی',
                  'اصلي غوښتنه بیا هڅه کړئ',
                ),
              ),
            ),
            if (_pending!['state'] == 'rejected')
              OutlinedButton(
                onPressed: _busy
                    ? null
                    : () => _run(() async {
                        await widget.commands.archiveRejected();
                        _pending = null;
                        _selected.clear();
                        _records.clear();
                        _lines.clear();
                      }),
                child: Text(
                  t(
                    'Archive rejected request and prepare correction',
                    'بایگانی درخواست ردشده و آماده‌سازی اصلاح',
                    'رد شوې غوښتنه وساتئ او سمون چمتو کړئ',
                  ),
                ),
              ),
          ] else ...[
            DropdownButtonFormField<String>(
              initialValue: action,
              isExpanded: true,
              decoration: InputDecoration(
                labelText: t('Operation', 'عملیات', 'عملیات'),
              ),
              items: options
                  .map(
                    (entry) => DropdownMenuItem(
                      value: entry.key,
                      child: Text(
                        t(entry.value.$2, entry.value.$3, entry.value.$4),
                      ),
                    ),
                  )
                  .toList(),
              onChanged: _busy
                  ? null
                  : (value) => setState(() {
                      _action = value;
                      _selected.clear();
                      _lines.clear();
                      field('method', 'cash').text = 'cash';
                    }),
            ),
            if (action != null) ...[
              _input(
                'date',
                'Business date (YYYY-MM-DD)',
                'تاریخ کاری (YYYY-MM-DD)',
                'کاري نېټه (YYYY-MM-DD)',
                initial: _today,
              ),
              if (action == 'sale') ...[
                _pick(
                  'customer',
                  'customers',
                  'Customer',
                  'مشتری',
                  'پېرودونکی',
                ),
                _pick('medicine', 'medicines', 'Medicine', 'دوا', 'درمل'),
                _input(
                  'price',
                  'Unit sale price',
                  'قیمت فروش واحد',
                  'د واحد د پلور بیه',
                  initial: '0',
                  numeric: true,
                ),
                _input(
                  'prescription',
                  'Prescription reference',
                  'شماره نسخه',
                  'د نسخې شمېره',
                ),
                Text(
                  t(
                    'This sale is pending until the server confirms stock and customer credit. Do not treat it as a completed sale while offline.',
                    'این فروش تا تأیید موجودی و اعتبار مشتری توسط سرور در انتظار است. در حالت آفلاین آن را فروش تکمیل‌شده تلقی نکنید.',
                    'دا پلور د سرور له خوا د ذخیرې او اعتبار تر تایید پورې پاتې دی. په نالیکي حالت کې یې بشپړ پلور مه ګڼئ.',
                  ),
                ),
              ],
              if (action == 'order') ...[
                _pick(
                  'supplier',
                  'suppliers',
                  'Supplier',
                  'عرضه‌کننده',
                  'عرضه کوونکی',
                ),
                _pick('medicine', 'medicines', 'Medicine', 'دوا', 'درمل'),
              ],
              if (['submit', 'approve', 'cancel', 'capture'].contains(action))
                _pick(
                  'order',
                  'purchase_orders',
                  'Purchase order',
                  'سفارش خرید',
                  'د پېرود امر',
                ),
              if (['post', 'invoice'].contains(action))
                _pick(
                  'receipt',
                  'goods_receipts',
                  'Goods receipt',
                  'رسید اجناس',
                  'د توکو رسید',
                ),
              if (['customer', 'return'].contains(action))
                _pick(
                  'sale',
                  'sales',
                  'Sale invoice',
                  'صورت‌حساب فروش',
                  'د پلور بل',
                ),
              if (['supplier', 'credit'].contains(action))
                _pick(
                  'invoice',
                  'purchase_invoices',
                  'Supplier invoice',
                  'صورت‌حساب عرضه‌کننده',
                  'د عرضه کوونکي بل',
                ),
              if (['adjust', 'writeoff', 'credit'].contains(action))
                _pick(
                  'batch',
                  'inventory',
                  'Medicine batch',
                  'بچ دوا',
                  'د درملو بچ',
                ),
              if (['approve_closing', 'reopen'].contains(action))
                _pick(
                  'closing',
                  'daily_closings',
                  'Daily closing',
                  'حساب روزانه',
                  'ورځنی حساب',
                ),
              if (['reverse_customer', 'reverse_supplier'].contains(action))
                _pick(
                  'payment',
                  action == 'reverse_customer'
                      ? 'customer_settlements'
                      : 'supplier_payments',
                  'Original payment',
                  'پرداخت اصلی',
                  'اصلي تادیه',
                ),
              if (action == 'close')
                _pick(
                  'shift',
                  'cashier_shifts',
                  'Cashier shift',
                  'نوبت صندوق',
                  'د صندوق نوبت',
                ),
              if (['capture', 'return'].contains(action))
                _pick(
                  'line',
                  '',
                  'Invoice item',
                  'قلم صورت‌حساب',
                  'د بل توکی',
                  rows: lineRows,
                ),
              if ([
                'sale',
                'order',
                'capture',
                'return',
                'adjust',
                'credit',
              ].contains(action))
                _input(
                  'qty',
                  'Quantity / adjustment',
                  'مقدار / تعدیل',
                  'مقدار / سمون',
                  initial: '1',
                  numeric: true,
                ),
              if (['order', 'capture'].contains(action))
                _input(
                  'cost',
                  'Unit cost',
                  'قیمت خرید واحد',
                  'د واحد بیه',
                  initial: '0',
                  numeric: true,
                ),
              if (action == 'capture') ...[
                _input(
                  'price',
                  'Sale price',
                  'قیمت فروش',
                  'د پلور بیه',
                  initial: '0',
                  numeric: true,
                ),
                _input('batch', 'Batch number', 'شماره بچ', 'د بچ شمېره'),
                _input(
                  'expiry',
                  'Expiry date (YYYY-MM-DD)',
                  'تاریخ انقضا (YYYY-MM-DD)',
                  'د پای نېټه (YYYY-MM-DD)',
                ),
              ],
              if (['sale', 'order', 'capture', 'return'].contains(action)) ...[
                OutlinedButton(
                  onPressed: _busy ? null : _addLine,
                  child: Text(t('Add item', 'افزودن قلم', 'توکی زیاتول')),
                ),
                for (var i = 0; i < _lines.length; i++)
                  ListTile(
                    title: Text('${t('Item', 'قلم', 'توکی')} ${i + 1}'),
                    subtitle: Text(
                      '${_lines[i]['quantity'] ?? _lines[i]['received_quantity'] ?? _lines[i]['ordered_quantity']}',
                    ),
                    trailing: IconButton(
                      icon: const Icon(Icons.delete_outline),
                      onPressed: _busy
                          ? null
                          : () => setState(() => _lines.removeAt(i)),
                    ),
                  ),
              ],
              if ([
                'sale',
                'customer',
                'supplier',
                'credit',
                'open',
                'close',
                'finalize',
              ].contains(action))
                _input(
                  'amount',
                  'Amount / counted cash',
                  'مبلغ / نقد شمارش‌شده',
                  'مبلغ / شمېرل شوې نغدې',
                  initial: '0',
                  numeric: true,
                ),
              if (['sale', 'customer', 'supplier'].contains(action))
                DropdownButtonFormField<String>(
                  key: ValueKey(action),
                  initialValue: 'cash',
                  decoration: InputDecoration(
                    labelText: t(
                      'Payment method',
                      'روش پرداخت',
                      'د تادیې طریقه',
                    ),
                  ),
                  items: [
                    for (final method in [
                      'cash',
                      'bank',
                      if (action != 'supplier')
                        'mobile'
                      else ...[
                        'hawala',
                        'other',
                      ],
                    ])
                      DropdownMenuItem(
                        value: method,
                        child: Text(switch (method) {
                          'cash' => t('Cash', 'نقد', 'نغدې'),
                          'bank' => t('Bank', 'بانک', 'بانک'),
                          'mobile' => t(
                            'Mobile payment',
                            'پرداخت موبایلی',
                            'موبایلي تادیه',
                          ),
                          'hawala' => t('Hawala', 'حواله', 'حواله'),
                          _ => t('Other', 'سایر', 'نور'),
                        }),
                      ),
                  ],
                  onChanged: (method) =>
                      field('method', 'cash').text = method ?? 'cash',
                ),
              if (['customer', 'supplier', 'invoice'].contains(action))
                _input(
                  'reference',
                  'Payment / invoice reference',
                  'مرجع پرداخت / صورت‌حساب',
                  'د تادیې / بل حواله',
                ),
              if (action == 'invoice')
                _input(
                  'due',
                  'Due date (YYYY-MM-DD)',
                  'تاریخ سررسید (YYYY-MM-DD)',
                  'د ورکړې نېټه (YYYY-MM-DD)',
                  initial: _today,
                ),
              if ([
                'adjust',
                'writeoff',
                'return',
                'credit',
                'reopen',
                'reverse_customer',
                'reverse_supplier',
              ].contains(action))
                _input('reason', 'Reason', 'دلیل', 'لامل'),
              if (action == 'return')
                Text(
                  t(
                    'Returns reduce outstanding debt first; excess is refunded to original payment methods.',
                    'مرجوعی ابتدا بدهی را کاهش می‌دهد؛ مازاد با روش‌های پرداخت اصلی بازپرداخت می‌شود.',
                    'بېرته ستنول لومړی پور کموي؛ پاتې پیسې د اصلي تادیې لارو بېرته ورکول کېږي.',
                  ),
                ),
              FilledButton(
                onPressed: _busy || !options.any((entry) => entry.key == action)
                    ? null
                    : _queue,
                child: Text(
                  t(
                    'Save request for synchronization',
                    'ذخیره درخواست برای همگام‌سازی',
                    'د همغږۍ لپاره غوښتنه خوندي کړئ',
                  ),
                ),
              ),
            ],
          ],
        ],
      ),
    );
  }
}
