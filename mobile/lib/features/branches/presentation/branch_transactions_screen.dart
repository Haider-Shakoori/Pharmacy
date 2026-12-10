import 'dart:async';
import 'dart:convert';

import 'package:businessos_pharmacy/core/branches/branch_command_policy.dart';
import 'package:businessos_pharmacy/core/branches/branch_stream_policy.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command_journal.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_read_workspace.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_csv_files.dart';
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
    'complete_correction': (
      'purchase.correction.complete.v1',
      'Edit and post replacement draft',
      'ویرایش و ثبت پیش‌نویس جایگزین',
      'بدیله مسوده سمه او ثبت کړئ',
    ),
    'purchase_correction': (
      'purchase.correction.v1',
      'Correct unpaid posted purchase',
      'اصلاح خرید ثبت‌شده پرداخت‌نشده',
      'د ناتادیه ثبت شوي پېرود سمون',
    ),
    'purchase_return': (
      'purchase.return.v1',
      'Return stock with confirmed settlement',
      'برگشت موجودی با تسویه تأییدشده',
      'زېرمتون له تایید شوې تادیې سره بېرته ورکول',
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
  String? _loadedScopeRevision;
  bool _purchaseReturns = false, _purchaseCorrections = false;
  bool _csvMedicines = false, _csvInventory = false;
  Map<String, dynamic>? _returnPreview;
  String? _returnPreviewInput;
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

  void _clearAuthorizedView() {
    _records.clear();
    _selected.clear();
    _permissions = {};
    _loadedScopeRevision = null;
    _lines.clear();
    _clearReturnPreview();
    _csvMedicines = false;
    _csvInventory = false;
    _purchaseReturns = false;
    _purchaseCorrections = false;
    _action = null;
    _pending = null;
  }

  Future<void> _checkAuthority() async {
    if (_checkingAuthority || _busy || !mounted) return;
    _checkingAuthority = true;
    try {
      final grant = await widget.grants.authorize();
      if (!grant.scope.locationsFor(widget.branch).contains(widget.location) ||
          (_loadedScopeRevision != null &&
              _loadedScopeRevision != grant.scope.revision)) {
        throw StateError('revoked');
      }
    } on Object {
      if (mounted) setState(_clearAuthorizedView);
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
        _clearReturnPreview();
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
      final initial = await widget.grants.authorize();
      if (!initial.scope
          .locationsFor(widget.branch)
          .contains(widget.location)) {
        throw StateError('revoked');
      }
      if (_loadedScopeRevision != null &&
          _loadedScopeRevision != initial.scope.revision) {
        if (mounted) setState(_clearAuthorizedView);
        throw StateError('Refresh records after authority changes.');
      }
      await work();
      final grant = await widget.grants.authorize();
      if (!grant.scope.locationsFor(widget.branch).contains(widget.location) ||
          initial.scope.revision != grant.scope.revision) {
        throw StateError('revoked');
      }
    } on Object {
      // Never render cached data after authority failure. Requests remain in
      // secure storage, including those whose server response was interrupted.
      try {
        final grant = await widget.grants.authorize();
        if (!grant.scope
                .locationsFor(widget.branch)
                .contains(widget.location) ||
            (_loadedScopeRevision != null &&
                _loadedScopeRevision != grant.scope.revision)) {
          throw StateError('revoked');
        }
      } on Object {
        if (mounted) setState(_clearAuthorizedView);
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
    final registration = await widget.commands.registrations.load();
    final current = await widget.grants.authorize();
    if (current.scope.revision != grant.scope.revision ||
        !current.scope.locationsFor(widget.branch).contains(widget.location)) {
      throw StateError('Authority changed while loading records.');
    }
    if (!mounted) return;
    setState(() {
      _loadedScopeRevision = grant.scope.revision;
      _permissions = grant.scope.permissions;
      _purchaseReturns = registration?.supportsPurchaseReturn == true;
      _purchaseCorrections = registration?.supportsPurchaseCorrection == true;
      _csvMedicines =
          registration?.supportsNativeCsv == true &&
          grant.scope.mode == 'all' &&
          grant.scope.permissions.contains('medicines.manage');
      _csvInventory =
          registration?.supportsNativeCsv == true &&
          grant.scope.permissions.containsAll({
            'inventory.manage',
            'inventory.adjust',
            'accounting.manage',
          });
      _records
        ..clear()
        ..addAll(loaded);
      _selected.clear();
      _lines.clear();
      _pending = pending;
      _clearReturnPreview();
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
              if (_action == 'purchase_return') {
                _clearReturnPreview();
                if (name == 'purchase_line') _selected.remove('batch');
              }
              if (name == 'invoice') {
                _selected.remove('batch');
                _selected.remove('purchase_line');
              }
              if (name == 'order' || name == 'sale') {
                _selected.remove('line');
                _lines.clear();
                if (_action == 'complete_correction' && name == 'order') {
                  _selected.remove('medicine');
                  for (final item in _correctionExpected()) {
                    _lines.add({
                      'medicine_id': item['medicine_id'],
                      'ordered_quantity': item['ordered_quantity'],
                      'unit_cost': item['unit_cost'],
                      'discount_amount': item['discount_amount'],
                      'landed_cost_allocated': item['landed_cost_allocated'],
                    });
                  }
                }
              }
              if (_action == 'complete_correction' && name == 'medicine') {
                final current = _lines
                    .where((row) => row['medicine_id'] == id)
                    .firstOrNull;
                field('qty').text =
                    current?['ordered_quantity']?.toString() ?? '1';
                field('cost').text = current?['unit_cost']?.toString() ?? '0';
                field('discount').text =
                    current?['discount_amount']?.toString() ?? '0';
                field('landed').text =
                    current?['landed_cost_allocated']?.toString() ?? '0';
                field('batch').text =
                    current?['batch_number']?.toString() ?? '';
                field('manufactured').text =
                    current?['manufactured_at']?.toString() ?? '';
                field('expiry').text = current?['expires_at']?.toString() ?? '';
                field('price').text = current?['sale_price']?.toString() ?? '';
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
    onChanged: _action == 'purchase_return' && (name == 'qty' || name == 'date')
        ? (_) => setState(_clearReturnPreview)
        : null,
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

  List<Map<String, dynamic>> _correctionExpected() =>
      ((selected('order')['lines'] as List?) ?? [])
          .cast<Map<String, dynamic>>()
          .map(
            (line) => <String, dynamic>{
              for (final key in [
                'id',
                'medicine_id',
                'ordered_quantity',
                'unit_cost',
                'discount_amount',
                'landed_cost_allocated',
              ])
                key: line[key],
            },
          )
          .toList();

  void _addLine() {
    try {
      final action = _action;
      if (action == 'complete_correction') {
        selected('order');
        final medicine = selected('medicine')['id'];
        String? optional(String name) =>
            value(name).isEmpty ? null : value(name);
        final revised = <String, dynamic>{
          'medicine_id': medicine,
          'ordered_quantity': decimal('qty', positive: true),
          'unit_cost': decimal('cost'),
          'discount_amount': decimal('discount'),
          'landed_cost_allocated': decimal('landed'),
          'batch_number': optional('batch'),
          'manufactured_at': optional('manufactured'),
          'expires_at': optional('expiry'),
          'sale_price': value('price').isEmpty ? null : decimal('price'),
        };
        setState(() {
          final index = _lines.indexWhere(
            (row) => row['medicine_id'] == medicine,
          );
          if (index < 0) {
            _lines.add(revised);
          } else {
            _lines[index] = revised;
          }
        });
        return;
      }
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

  Map<String, dynamic> _returnInput() {
    final invoice = selected('invoice');
    final batch = selected('batch');
    final line = selected('purchase_line');
    return {
      'order_id': invoice['purchase_order_id'],
      'invoice_id': invoice['id'],
      'supplier_id': invoice['supplier_id'],
      'receipt_line_id': line['id'],
      'batch_id': batch['id'],
      'location_id': widget.location,
      'quantity': decimal('qty', positive: true),
      'landed_cost_treatment': value('landed_treatment'),
      'business_date': value('date'),
    };
  }

  void _clearReturnPreview() {
    _returnPreview = null;
    _returnPreviewInput = null;
    _fields['refund_amount']?.clear();
  }

  Future<void> _calculateReturn() => _run(() async {
    _clearReturnPreview();
    final input = _returnInput();
    final grant = await widget.grants.authorize();
    final registration = await widget.commands.registrations.load();
    if (registration == null) throw StateError('Sign in again.');
    final preview = await widget.commands.transport.nativeReturnPreview(
      registration: registration,
      scope: grant.scope,
      branch: widget.branch,
      location: widget.location,
      input: input,
    );
    if (!mounted) return;
    _returnPreview = preview;
    _returnPreviewInput = jsonEncode(input);
    field('refund_amount').text = '';
  });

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
      case 'complete_correction':
        final draft = selected('order');
        if (draft['status'] != 'draft' ||
            !(draft['number'] as String).startsWith('PO-COR-') ||
            draft['stock_location_id'] != widget.location ||
            _lines.isEmpty) {
          throw const FormatException(
            'Review the linked draft and receipt lines.',
          );
        }
        payload.addAll({
          'purchase_order_id': draft['id'],
          'expected_total': draft['grand_total'],
          'expected_lines': _correctionExpected(),
          'lines': List.of(_lines),
          'due_date': value('due'),
        });
      case 'purchase_correction':
        final document = selected('invoice');
        final orderId = document['purchase_order_id'];
        final receipts = (_records['goods_receipts'] ?? [])
            .where(
              (row) =>
                  row['purchase_order_id'] == orderId &&
                  row['stock_location_id'] == widget.location &&
                  row['status'] == 'posted',
            )
            .toList();
        if (document['status'] != 'open' ||
            !FixedDecimal.parse(document['paid_total'].toString()).isZero ||
            orderId == null ||
            receipts.isEmpty ||
            !receipts.any((row) => row['id'] == document['goods_receipt_id'])) {
          throw const FormatException(
            'Only unpaid posted purchases can be corrected.',
          );
        }
        payload.addAll({
          'order_id': orderId,
          'invoice_id': document['id'],
          'supplier_id': document['supplier_id'],
          'expected_total': document['grand_total'],
          'expected_receipt_ids': receipts.map((row) => row['id']).toList(),
          'reason': value('reason'),
        });
      case 'purchase_return':
        final input = _returnInput();
        final preview = _returnPreview;
        final grant = await widget.grants.authorize();
        if (preview == null ||
            _returnPreviewInput != jsonEncode(input) ||
            preview['scope_revision'] != grant.scope.revision) {
          throw StateError('Calculate the current return before confirming.');
        }
        final refund = FixedDecimal.parse(decimal('refund_amount'));
        if (refund !=
                FixedDecimal.parse(preview['confirmed_refund'] as String) ||
            (refund.isPositive && value('reference').isEmpty)) {
          throw const FormatException(
            'Confirm the exact received refund or supplier credit.',
          );
        }
        payload.addAll({
          ...input,
          for (final name in [
            'expected_quantity',
            'expected_total',
            'expected_paid',
            'expected_due',
            'expected_credit',
            'expected_inventory_value',
          ])
            name: preview[name],
          'confirmed_refund': refund.toString(),
          'settlement_method': value('method'),
          'refund_reference': value('reference').isEmpty
              ? null
              : value('reference'),
          'reason': value('reason'),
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
    _clearReturnPreview();
    _lines.clear();
    _message = t(
      'Request saved. Synchronize to confirm posting.',
      'درخواست ذخیره شد. برای تأیید ثبت همگام‌سازی کنید.',
      'غوښتنه خوندي شوه. د ثبت تایید لپاره همغږي وکړئ.',
    );
  });

  Future<void> _saveCsvTemplate(String kind) => _run(() async {
    final grant = await widget.grants.authorize();
    final user = await widget.commands.registrations.load();
    if (user == null) throw StateError('Sign in again.');
    final csv = await widget.commands.transport.nativeCsvTemplate(
      registration: user,
      scope: grant.scope,
      branch: widget.branch,
      location: widget.location,
      kind: kind,
    );
    final current = await widget.grants.authorize();
    final currentUser = await widget.commands.registrations.load();
    if (!mounted ||
        current.scope.revision != grant.scope.revision ||
        current.scope.revision != _loadedScopeRevision ||
        !current.scope.locationsFor(widget.branch).contains(widget.location) ||
        currentUser == null ||
        currentUser.tenantId != user.tenantId ||
        currentUser.userId != user.userId ||
        currentUser.activationId != user.activationId) {
      throw StateError('Refresh authorization before saving the CSV.');
    }
    await StandaloneCsvFiles.save('$kind-template.csv', csv);
  });

  Future<void> _queueCsv(String kind) => _run(() async {
    final csv = await StandaloneCsvFiles.pick();
    if (csv == null || !mounted) return;
    if (utf8.encode(csv).length > 48000) {
      throw const FormatException(
        'CSV exceeds 48 KB. Split the file or use the web application.',
      );
    }
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (dialog) => AlertDialog(
        title: Text(
          t(
            'Confirm CSV import',
            'تأیید وارد کردن CSV',
            'د CSV واردول تایید کړئ',
          ),
        ),
        content: Text(
          t(
            'Submit the selected CSV to the server using the current authorized scope. No local stock will be posted before confirmation.',
            'فایل CSV انتخاب‌شده با مجوز فعلی به سرور ارسال می‌شود. پیش از تأیید، موجودی محلی ثبت نمی‌شود.',
            'ټاکل شوی CSV به د اوسني اجازه لرونکي حدودو سره سرور ته واستول شي. تر تایید مخکې محلي زېرمتون نه ثبتېږي.',
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(dialog, false),
            child: Text(t('Cancel', 'لغو', 'لغوه')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(dialog, true),
            child: Text(t('Save request', 'ذخیره درخواست', 'غوښتنه خوندي کړئ')),
          ),
        ],
      ),
    );
    if (confirmed != true || !mounted) return;
    final current = await widget.grants.authorize();
    if (current.scope.revision != _loadedScopeRevision ||
        !current.scope.locationsFor(widget.branch).contains(widget.location)) {
      throw StateError('Refresh authorization before importing CSV.');
    }
    await widget.commands.enqueue(
      widget.branch,
      widget.location,
      'native.csv.import.v1',
      {'kind': kind, 'csv': csv},
    );
    _pending = await widget.commands.pending();
    _message = t(
      'CSV request retained. Synchronize to import.',
      'درخواست CSV ذخیره شد. برای وارد کردن همگام‌سازی کنید.',
      'د CSV غوښتنه خوندي شوه. د واردولو لپاره همغږي وکړئ.',
    );
  });

  @override
  Widget build(BuildContext context) {
    final options = _actions.entries
        .where(
          (entry) =>
              (entry.key != 'purchase_return' || _purchaseReturns) &&
              (![
                    'purchase_correction',
                    'complete_correction',
                  ].contains(entry.key) ||
                  _purchaseCorrections) &&
              BranchCommandPolicy.allowed(entry.value.$1, {
                'operation': entry.key,
                if (entry.key == 'purchase_return')
                  'confirmed_refund': '0.0000',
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
            if (_csvMedicines) ...[
              OutlinedButton(
                onPressed: _busy ? null : () => _saveCsvTemplate('medicines'),
                child: Text(
                  t(
                    'Download medicine CSV',
                    'دانلود CSV دوا',
                    'د درملو CSV ښکته کړئ',
                  ),
                ),
              ),
              OutlinedButton(
                onPressed: _busy ? null : () => _queueCsv('medicines'),
                child: Text(
                  t(
                    'Import medicine CSV',
                    'وارد کردن CSV دوا',
                    'د درملو CSV واردول',
                  ),
                ),
              ),
            ],
            if (_csvInventory) ...[
              OutlinedButton(
                onPressed: _busy ? null : () => _saveCsvTemplate('inventory'),
                child: Text(
                  t(
                    'Download inventory CSV',
                    'دانلود CSV موجودی',
                    'د زېرمتون CSV ښکته کړئ',
                  ),
                ),
              ),
              OutlinedButton(
                onPressed: _busy ? null : () => _queueCsv('inventory'),
                child: Text(
                  t(
                    'Import inventory CSV',
                    'وارد کردن CSV موجودی',
                    'د زېرمتون CSV واردول',
                  ),
                ),
              ),
            ],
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
                      _clearReturnPreview();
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
              if (action == 'complete_correction') ...[
                _pick(
                  'order',
                  'purchase_orders',
                  'Linked replacement draft',
                  'پیش‌نویس جایگزین مرتبط',
                  'تړلې بدیله مسوده',
                  rows: (_records['purchase_orders'] ?? [])
                      .where(
                        (row) =>
                            row['status'] == 'draft' &&
                            (row['number'] as String? ?? '').startsWith(
                              'PO-COR-',
                            ) &&
                            row['stock_location_id'] == widget.location,
                      )
                      .toList(),
                ),
                _pick(
                  'medicine',
                  'medicines',
                  'Medicine to edit or add',
                  'دوا برای ویرایش یا افزودن',
                  'د سمون یا زیاتولو درمل',
                ),
                _input(
                  'qty',
                  'Quantity',
                  'مقدار',
                  'مقدار',
                  initial: '1',
                  numeric: true,
                ),
                _input(
                  'cost',
                  'Unit cost',
                  'قیمت خرید',
                  'د پېرود بیه',
                  initial: '0',
                  numeric: true,
                ),
                _input(
                  'discount',
                  'Discount',
                  'تخفیف',
                  'تخفیف',
                  initial: '0',
                  numeric: true,
                ),
                _input(
                  'landed',
                  'Landed cost',
                  'هزینه جانبی',
                  'اضافي لګښت',
                  initial: '0',
                  numeric: true,
                ),
                _input(
                  'batch',
                  'Batch number (optional)',
                  'شماره بچ (اختیاری)',
                  'د بچ شمېره (اختیاري)',
                ),
                _input(
                  'manufactured',
                  'Manufacture date (optional)',
                  'تاریخ تولید (اختیاری)',
                  'د جوړېدو نېټه (اختیاري)',
                ),
                _input(
                  'expiry',
                  'Expiry date (YYYY-MM-DD)',
                  'تاریخ انقضا',
                  'د ختمېدو نېټه',
                ),
                _input(
                  'price',
                  'Sale price (optional)',
                  'قیمت فروش (اختیاری)',
                  'د پلور بیه (اختیاري)',
                  numeric: true,
                ),
                OutlinedButton(
                  onPressed: _busy ? null : _addLine,
                  child: Text(
                    t(
                      'Add or update line',
                      'افزودن یا به‌روزرسانی قلم',
                      'توکی زیات یا سم کړئ',
                    ),
                  ),
                ),
                for (var i = 0; i < _lines.length; i++)
                  ListTile(
                    title: Text(
                      _label(
                        (_records['medicines'] ?? []).firstWhere(
                          (row) => row['id'] == _lines[i]['medicine_id'],
                          orElse: () => {'id': _lines[i]['medicine_id']},
                        ),
                      ),
                    ),
                    subtitle: Text(
                      '${_lines[i]['ordered_quantity']} × ${_lines[i]['unit_cost']} AFN',
                    ),
                    trailing: IconButton(
                      icon: const Icon(Icons.delete_outline),
                      onPressed: _busy
                          ? null
                          : () => setState(() => _lines.removeAt(i)),
                    ),
                  ),
                Text(
                  t(
                    'Posting requires server confirmation of the corrected stock and unpaid supplier invoice.',
                    'ثبت نیازمند تأیید سرور برای موجودی اصلاح‌شده و فاکتور پرداخت‌نشده است.',
                    'ثبت د سم شوي زېرمتون او ناتادیه بل لپاره د سرور تایید غواړي.',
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
              if ([
                'supplier',
                'credit',
                'purchase_return',
                'purchase_correction',
              ].contains(action))
                _pick(
                  'invoice',
                  'purchase_invoices',
                  'Supplier invoice',
                  'صورت‌حساب عرضه‌کننده',
                  'د عرضه کوونکي بل',
                ),
              if (action == 'purchase_return') ...[
                _pick(
                  'purchase_line',
                  '',
                  'Original receipt line',
                  'قلم رسید اصلی',
                  'د اصلي رسید توکی',
                  rows: (_records['goods_receipts'] ?? [])
                      .where(
                        (r) =>
                            r['id'] ==
                            _selected['invoice']?['goods_receipt_id'],
                      )
                      .expand(
                        (r) => (r['lines'] as List? ?? [])
                            .whereType<Map<String, dynamic>>(),
                      )
                      .map(
                        (r) => {
                          ...r,
                          'name':
                              '${r['batch_number'] ?? ''} · ${r['received_quantity']}',
                        },
                      )
                      .toList(),
                ),
                _pick(
                  'batch',
                  'inventory',
                  'Original batch',
                  'بچ اصلی',
                  'اصلي بچ',
                  rows: (_records['inventory'] ?? [])
                      .where(
                        (r) =>
                            r['goods_receipt_id'] ==
                                _selected['invoice']?['goods_receipt_id'] &&
                            r['medicine_id'] ==
                                _selected['purchase_line']?['medicine_id'],
                      )
                      .toList(),
                ),
                _input(
                  'qty',
                  'Return quantity',
                  'مقدار برگشت',
                  'د بېرته ورکولو مقدار',
                  initial: '1',
                  numeric: true,
                ),
                _input(
                  'refund_amount',
                  'Actual refund or credit received (AFN)',
                  'بازپرداخت یا اعتبار دریافت‌شده',
                  'ترلاسه شوې بېرته ورکړه یا اعتبار',
                  initial: '0',
                  numeric: true,
                ),
                DropdownButtonFormField<String>(
                  decoration: InputDecoration(
                    labelText: t(
                      'Landed cost treatment',
                      'هزینه جانبی',
                      'اضافي لګښت',
                    ),
                  ),
                  initialValue: value('landed_treatment').isEmpty
                      ? null
                      : value('landed_treatment'),
                  items: [
                    DropdownMenuItem(
                      value: 'refundable',
                      child: Text(
                        t('Refundable', 'قابل برگشت', 'بېرته ورکول کېږي'),
                      ),
                    ),
                    DropdownMenuItem(
                      value: 'non_refundable',
                      child: Text(
                        t(
                          'Non-refundable',
                          'غیرقابل برگشت',
                          'نه بېرته ورکول کېږي',
                        ),
                      ),
                    ),
                  ],
                  onChanged: _busy
                      ? null
                      : (v) => setState(() {
                          field('landed_treatment').text = v ?? '';
                          _clearReturnPreview();
                        }),
                ),
                DropdownButtonFormField<String>(
                  decoration: InputDecoration(
                    labelText: t(
                      'Settlement method',
                      'روش تسویه',
                      'د تادیې لاره',
                    ),
                  ),
                  initialValue: value('method'),
                  items: [
                    DropdownMenuItem(
                      value: 'cash',
                      child: Text(t('Cash', 'نقد', 'نغدې')),
                    ),
                    DropdownMenuItem(
                      value: 'bank',
                      child: Text(t('Bank', 'بانک', 'بانک')),
                    ),
                    DropdownMenuItem(
                      value: 'credit',
                      child: Text(
                        t(
                          'Supplier credit',
                          'اعتبار عرضه‌کننده',
                          'د عرضه کوونکي اعتبار',
                        ),
                      ),
                    ),
                  ],
                  onChanged: _busy
                      ? null
                      : (v) => field('method').text = v ?? 'cash',
                ),
                _input(
                  'reference',
                  'Settlement reference',
                  'مرجع تسویه',
                  'د تادیې مرجع',
                ),
                Text(
                  t(
                    'Confirm the credit with the supplier. The server checks the exact allocation before posting.',
                    'اعتبار را با عرضه‌کننده تأیید کنید. سرور محاسبه دقیق را بررسی می‌کند.',
                    'اعتبار له عرضه کوونکي سره تایید کړئ. سرور دقیق حساب ګوري.',
                  ),
                ),
              ],
              if (action == 'purchase_correction')
                Text(
                  t(
                    'The original unpaid receipt will be reversed and a linked draft created after server confirmation.',
                    'پس از تأیید سرور رسید اصلی برگشت و پیش‌نویس مرتبط ایجاد می‌شود.',
                    'د سرور له تایید وروسته اصلي رسید بېرته ګرځي او تړلې مسوده جوړېږي.',
                  ),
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
              if (action == 'invoice' || action == 'complete_correction')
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
                'purchase_return',
                'purchase_correction',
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
              if (action == 'purchase_return') ...[
                OutlinedButton(
                  onPressed: _busy ? null : _calculateReturn,
                  child: Text(
                    t(
                      'Calculate server return',
                      'محاسبه برگشت از سرور',
                      'د سرور بېرته ورکړه محاسبه کړئ',
                    ),
                  ),
                ),
                if (_returnPreview != null) ...[
                  Text(
                    '${t('Calculated supplier credit', 'اعتبار محاسبه‌شده تأمین‌کننده', 'محاسبه شوی د عرضه کوونکي اعتبار')}: AFN ${_returnPreview!['expected_credit']}',
                  ),
                  Text(
                    '${t('Stock value removed', 'ارزش موجودی برگشتی', 'د بېرته ورکړل شوي زېرمتون ارزښت')}: AFN ${_returnPreview!['expected_inventory_value']}',
                  ),
                  Text(
                    '${t('Remaining payable', 'بدهی باقی‌مانده', 'پاتې پور')}: AFN ${_returnPreview!['revised_due']}',
                  ),
                  Text(
                    '${t('Required confirmed refund or credit', 'بازپرداخت یا اعتبار لازم', 'اړینه تایید شوې بېرته ورکړه یا اعتبار')}: AFN ${_returnPreview!['confirmed_refund']}',
                  ),
                ],
              ],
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
