import 'dart:async';

import 'package:businessos_pharmacy/core/branches/mobile_branch_command.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command_journal.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';

typedef BranchReferenceLoader = Future<Map<String, dynamic>> Function(
  String kind, {
  String? id,
  String? after,
  String? query,
});

/// Rendered only under a verified branch/location gate. Reference lists are
/// ephemeral, live, permission-filtered and never persisted into another branch.
class BranchCommandPanel extends StatefulWidget {
  const BranchCommandPanel({
    required this.scope,
    required this.branch,
    required this.location,
    required this.journal,
    required this.references,
    required this.onChanged,
    required this.disabled,
    super.key,
  });
  final MobileBranchScope scope;
  final String branch, location;
  final MobileBranchCommandJournal journal;
  final BranchReferenceLoader references;
  final VoidCallback onChanged;
  final bool disabled;

  @override
  State<BranchCommandPanel> createState() => _BranchCommandPanelState();
}

class _BranchCommandPanelState extends State<BranchCommandPanel> {
  MobileBranchCommandType? _type;
  Map<String, dynamic>? _pending;
  final _selected = <String, Map<String, dynamic>>{};
  final _fields = <String, TextEditingController>{};
  final _lines = <Map<String, Object?>>[];
  final _settlements = <Map<String, Object?>>[];
  String? _day, _lineId, _message;
  String _method = 'cash',
      _operation = 'submit',
      _reasonCode = 'count_correction';
  bool _busy = false, _ready = false;
  int _form = 0;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);

  @override
  void initState() {
    super.initState();
    unawaited(_loadPending());
  }

  @override
  void dispose() {
    for (final field in _fields.values) {
      field.dispose();
    }
    super.dispose();
  }

  TextEditingController _field(String key) =>
      _fields.putIfAbsent(key, () => TextEditingController());
  String _value(String key) => _fields[key]?.text.trim() ?? '';
  String? _optional(String key) => _value(key).isEmpty ? null : _value(key);
  String _id(String key) => _selected[key]?['id'] as String? ?? '';
  String _property(String key, String name) =>
      _selected[key]?[name]?.toString() ?? '';
  String _date() => _day ?? '';
  bool get _locked => widget.disabled || _busy || !_ready;
  bool _allowed(MobileBranchCommandType type) =>
      widget.scope.permissions.containsAll(
        type.requiredPermissions(const {}),
      ) ||
      (type == MobileBranchCommandType.transitionPurchase &&
          widget.scope.permissions.contains('purchases.approve'));

  Future<void> _loadPending() async {
    try {
      final pending = await widget.journal.pending();
      if (mounted) {
        setState(() {
          _pending = pending;
          _ready = true;
        });
      }
    } catch (_) {
      if (mounted) {
        setState(
          () => _message = t(
            'Command authority unavailable.',
            'دسترسی عملیات موجود نیست.',
            'د عملیاتو اجازه نشته.',
          ),
        );
      }
    }
  }

  void _reset(MobileBranchCommandType? type) {
    setState(() {
      _type = type;
      _form++;
      _selected.clear();
      _lines.clear();
      _settlements.clear();
      for (final field in _fields.values) {
        field.clear();
      }
      _lineId = null;
      _day = null;
      _message = null;
      _method = 'cash';
      _operation = widget.scope.permissions.contains('purchases.manage')
          ? 'submit'
          : 'approve';
      _reasonCode = 'count_correction';
    });
  }

  String _label(MobileBranchCommandType value) => switch (value) {
    MobileBranchCommandType.createPurchase => t(
      'Create purchase order',
      'ایجاد سفارش خرید',
      'د پیرود امر جوړول',
    ),
    MobileBranchCommandType.transitionPurchase => t(
      'Purchase order action',
      'عملیات سفارش خرید',
      'د پیرود امر عملیات',
    ),
    MobileBranchCommandType.captureReceipt => t(
      'Capture goods receipt',
      'ثبت رسید اجناس',
      'د توکو رسید ثبتول',
    ),
    MobileBranchCommandType.postReceipt => t(
      'Post goods receipt',
      'ثبت موجودی رسید',
      'د رسید ذخیره ثبتول',
    ),
    MobileBranchCommandType.postInvoice => t(
      'Post supplier invoice',
      'ثبت بل تأمین‌کننده',
      'د عرضه کوونکي بل ثبتول',
    ),
    MobileBranchCommandType.adjustInventory => t(
      'Adjust inventory',
      'تعدیل موجودی',
      'ذخیره اصلاحول',
    ),
    MobileBranchCommandType.expiredWriteOff => t(
      'Write off expired stock',
      'حذف موجودی منقضی',
      'تاریخ تېره ذخیره حذفول',
    ),
    MobileBranchCommandType.returnSale => t(
      'Customer return',
      'برگشت مشتری',
      'د پېرودونکي بېرته ورکول',
    ),
    MobileBranchCommandType.checkout => t(
      'Online credit / non-cash sale',
      'فروش آنلاین قرض / غیرنقدی',
      'انلاین پور / غیر نغدي پلور',
    ),
    MobileBranchCommandType.customerPayment => t(
      'Customer payment',
      'پرداخت مشتری',
      'د پېرودونکي تادیه',
    ),
    MobileBranchCommandType.supplierPayment => t(
      'Supplier payment',
      'پرداخت تأمین‌کننده',
      'د عرضه کوونکي تادیه',
    ),
    MobileBranchCommandType.supplierCredit => t(
      'Supplier return / credit note',
      'برگشت به تأمین‌کننده',
      'عرضه کوونکي ته بېرته ورکول',
    ),
  };
  String _methodLabel(String value) => switch (value) {
    'cash' => t('Cash', 'نقد', 'نغدي'),
    'bank' => t('Bank', 'بانک', 'بانک'),
    'mobile' => t('Mobile payment', 'پرداخت موبایل', 'موبایلي تادیه'),
    'credit' => t('Credit', 'قرض', 'پور'),
    'hawala' => t('Hawala', 'حواله', 'حواله'),
    _ => t('Other', 'دیگر', 'نور'),
  };
  String _operationLabel(String value) => switch (value) {
    'submit' => t('Submit', 'ارسال', 'سپارل'),
    'approve' => t('Approve', 'تایید', 'تاییدول'),
    _ => t('Cancel', 'لغو', 'لغوه کول'),
  };
  String _reasonLabel(String value) => switch (value) {
    'count_correction' => t('Count correction', 'اصلاح شمارش', 'شمېر سمول'),
    'damage' => t('Damage', 'خرابی', 'زیان'),
    'wastage' => t('Wastage', 'ضایعات', 'ضایعات'),
    'found_stock' => t('Found stock', 'موجودی پیدا شده', 'موندل شوې ذخیره'),
    _ => t('Other', 'دیگر', 'نور'),
  };

  Widget _input(
    String key,
    String label, {
    bool number = false,
    String? hint,
  }) => Padding(
    padding: const EdgeInsets.only(top: 8),
    child: TextField(
      controller: _field(key),
      enabled: !_locked,
      keyboardType: number
          ? const TextInputType.numberWithOptions(decimal: true, signed: true)
          : TextInputType.text,
      decoration: InputDecoration(labelText: label, hintText: hint),
    ),
  );

  Widget _select(
    String label,
    String value,
    List<String> values,
    ValueChanged<String> change, {
    String Function(String)? display,
  }) => DropdownButtonFormField<String>(
    key: ValueKey((label, value, _form)),
    initialValue: values.contains(value) ? value : null,
    isExpanded: true,
    decoration: InputDecoration(labelText: label),
    items: values
        .map(
          (v) => DropdownMenuItem(value: v, child: Text(display?.call(v) ?? v)),
        )
        .toList(),
    onChanged: _locked
        ? null
        : (v) {
            if (v != null) change(v);
          },
  );

  Widget _pick(
    String slot,
    String kind,
    String label, {
    bool details = false,
    bool optional = false,
    bool Function(Map<String, dynamic>)? filter,
    String dependency = '',
  }) => _ReferencePicker(
    key: ValueKey((_form, slot, dependency)),
    kind: kind,
    label: label,
    load: widget.references,
    disabled: _locked,
    details: details,
    optional: optional,
    filter: filter,
    onDay: (date) {
      if (mounted) setState(() => _day = date);
    },
    onSelected: (row) {
      if (!mounted) return;
      setState(() {
        if (row == null) {
          _selected.remove(slot);
        } else {
          _selected[slot] = row;
        }
        if (slot == 'order') {
          _selected.remove('receipt');
          _lines.clear();
          _lineId = null;
        }
        if (slot == 'sale') {
          _lines.clear();
          _lineId = null;
          _settlements.clear();
        }
        if (slot == 'invoice') {
          _selected.remove('batch');
        }
      });
    },
  );

  List<Map<String, dynamic>> get _sourceLines {
    final parent = _type == MobileBranchCommandType.captureReceipt
        ? 'order'
        : 'sale';
    final raw = _selected[parent]?['lines'];
    return raw is List ? raw.whereType<Map<String, dynamic>>().toList() : [];
  }

  Widget _sourceLine() => DropdownButtonFormField<String>(
    key: ValueKey((
      _form,
      _id(_type == MobileBranchCommandType.captureReceipt ? 'order' : 'sale'),
      _lineId,
    )),
    initialValue: _sourceLines.any((row) => row['id'] == _lineId)
        ? _lineId
        : null,
    isExpanded: true,
    decoration: InputDecoration(
      labelText: t('Original line', 'قلم اصلی', 'اصلي کرښه'),
    ),
    items: _sourceLines
        .map(
          (row) => DropdownMenuItem(
            value: row['id'] as String,
            child: Text(
              '${row["description"]} · ${row["ordered_quantity"] ?? row["quantity"]}',
              overflow: TextOverflow.ellipsis,
            ),
          ),
        )
        .toList(),
    onChanged: _locked
        ? null
        : (id) {
            setState(() {
              _lineId = id;
              final row = _sourceLines.where((r) => r['id'] == id).firstOrNull;
              if (row != null && row['unit_cost'] != null) {
                _field('cost').text = row['unit_cost'].toString();
              }
            });
          },
  );

  void _addLine() {
    try {
      final type = _type!;
      final quantity = FixedDecimal.parse(_value('quantity'));
      if (!quantity.isPositive) {
        throw const FormatException('Invalid quantity.');
      }
      final source =
          type == MobileBranchCommandType.captureReceipt ||
          type == MobileBranchCommandType.returnSale;
      final id = source ? (_lineId ?? '') : _id('medicine');
      if (id.isEmpty) throw const FormatException('Select a line.');
      final identity = type == MobileBranchCommandType.captureReceipt
          ? 'purchase_order_line_id'
          : type == MobileBranchCommandType.returnSale
          ? 'sale_line_id'
          : 'medicine_id';
      if (_lines.any((row) => row[identity] == id) || _lines.length >= 100) {
        throw const FormatException('Duplicate line.');
      }
      final line = <String, Object?>{identity: id};
      if (type == MobileBranchCommandType.createPurchase) {
        final cost = FixedDecimal.parse(_value('cost'));
        if (cost.isNegative) throw const FormatException('Invalid cost.');
        line.addAll({
          'ordered_quantity': quantity.toString(),
          'unit_cost': cost.toString(),
          if (_optional('discount') != null)
            'discount_amount': _value('discount'),
          if (_optional('landed') != null)
            'landed_cost_allocated': _value('landed'),
        });
      } else if (type == MobileBranchCommandType.captureReceipt) {
        final cost = FixedDecimal.parse(_value('cost'));
        if (cost.isNegative) throw const FormatException('Invalid cost.');
        line.addAll({
          'received_quantity': quantity.toString(),
          'unit_cost': cost.toString(),
          if (_optional('bonus') != null) 'bonus_quantity': _value('bonus'),
          if (_optional('sale_price') != null)
            'sale_price': _value('sale_price'),
          if (_optional('batch_number') != null)
            'batch_number': _value('batch_number'),
          if (_optional('expiry') != null) 'expires_at': _value('expiry'),
          if (_optional('manufactured') != null)
            'manufactured_at': _value('manufactured'),
        });
      } else {
        line['quantity'] = quantity.toString();
      }
      setState(() => _lines.add(line));
    } catch (_) {
      setState(
        () => _message = t(
          'Check the selected line, quantity and price.',
          'قلم، مقدار و قیمت را بررسی کنید.',
          'کرښه، مقدار او بیه وګورئ.',
        ),
      );
    }
  }

  void _addPayment() {
    try {
      final amount = FixedDecimal.parse(_value('amount'));
      if (!amount.isPositive ||
          _settlements.any((row) => row['method'] == _method)) {
        throw const FormatException('Invalid settlement.');
      }
      setState(() {
        _settlements.add({
          'method': _method,
          'amount': amount.toString(),
          if (_optional('reference') != null) 'reference': _value('reference'),
        });
        _field('amount').clear();
        _field('reference').clear();
      });
    } catch (_) {
      setState(
        () => _message = t(
          'Check the amount and payment method.',
          'مبلغ و روش پرداخت را بررسی کنید.',
          'مبلغ او د تادیې طریقه وګورئ.',
        ),
      );
    }
  }

  Map<String, Object?> _payload() {
    final type = _type!;
    return switch (type) {
      MobileBranchCommandType.createPurchase => {
        'supplier_id': _id('supplier'),
        'order_date': _date(),
        'currency': 'AFN',
        'lines': _lines,
      },
      MobileBranchCommandType.transitionPurchase => {
        'purchase_order_id': _id('order'),
        'operation': _operation,
      },
      MobileBranchCommandType.captureReceipt => {
        'purchase_order_id': _id('order'),
        'received_at': _date(),
        'lines': _lines,
      },
      MobileBranchCommandType.postReceipt => {
        'goods_receipt_id': _id('receipt'),
      },
      MobileBranchCommandType.postInvoice => {
        'purchase_order_id': _id('order'),
        'goods_receipt_id': _id('receipt'),
        'supplier_invoice_number': _value('invoice_number'),
        'invoice_date': _date(),
        'expected_total': _property('order', 'grand_total'),
      },
      MobileBranchCommandType.adjustInventory => {
        'batch_id': _id('batch'),
        'expected_quantity': _property('batch', 'available_quantity'),
        'quantity_delta': _value('delta'),
        'reason_code': _reasonCode,
        'reason': _value('reason'),
        'business_date': _date(),
      },
      MobileBranchCommandType.expiredWriteOff => {
        'batch_id': _id('batch'),
        'quantity': _property('batch', 'available_quantity'),
        'reason': _value('reason'),
      },
      MobileBranchCommandType.returnSale => {
        'sale_id': _id('sale'),
        'business_date': _date(),
        'reason': _value('reason'),
        'expected_due': _property('sale', 'due_total'),
        'lines': _lines,
        'refunds': _settlements,
      },
      MobileBranchCommandType.checkout => {
        'business_date': _date(),
        'expected_total': _value('expected_total'),
        'lines': _lines,
        'payments': _settlements,
        if (_id('customer').isNotEmpty) 'customer_id': _id('customer'),
        if (_optional('prescription') != null)
          'prescription_reference': _value('prescription'),
      },
      MobileBranchCommandType.customerPayment => {
        'invoice_id': _id('sale'),
        'party_id': _property('sale', 'customer_id'),
        'expected_balance': _property('sale', 'due_total'),
        'amount': _value('amount'),
        'currency': 'AFN',
        'method': _method,
        'business_date': _date(),
        if (_optional('reference') != null) 'reference': _value('reference'),
      },
      MobileBranchCommandType.supplierPayment => {
        'invoice_id': _id('invoice'),
        'party_id': _property('invoice', 'supplier_id'),
        'expected_balance': _property('invoice', 'balance_due'),
        'amount': _value('amount'),
        'currency': 'AFN',
        'method': _method,
        'business_date': _date(),
        if (_optional('reference') != null) 'reference': _value('reference'),
      },
      MobileBranchCommandType.supplierCredit => {
        'invoice_id': _id('invoice'),
        'supplier_id': _property('invoice', 'supplier_id'),
        'batch_id': _id('batch'),
        'quantity': _value('quantity'),
        'expected_quantity': _property('batch', 'available_quantity'),
        'expected_due': _property('invoice', 'balance_due'),
        'expected_credit': FixedDecimal.parse(_value('quantity'))
            .multiply(FixedDecimal.parse(_property('batch', 'purchase_cost')))
            .toString(),
        'business_date': _date(),
        'reason': _value('reason'),
      },
    };
  }

  Future<bool> _confirm(String message) async =>
      await showDialog<bool>(
        context: context,
        builder: (dialog) => AlertDialog(
          title: Text(
            t('Confirm operation', 'تایید عملیات', 'عملیات تایید کړئ'),
          ),
          content: Text(message),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialog, false),
              child: Text(t('Cancel', 'لغو', 'لغوه کول')),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialog, true),
              child: Text(t('Confirm', 'تایید', 'تاییدول')),
            ),
          ],
        ),
      ) ??
      false;

  Future<void> _send({bool retry = false}) async {
    if (_locked || (retry && _pending?['can_retry'] != true)) return;
    final changed = _pending?['revision_changed'] == true;
    final confirmed = await _confirm(
      retry && changed
          ? t(
              'Branch authority has changed. Confirm the original request is still correct before retrying.',
              'دسترسی شعبه تغییر کرده است. پیش از ارسال دوباره، صحت درخواست اصلی را تایید کنید.',
              'د څانګې واک بدل شوی. له بیا استولو مخکې اصلي غوښتنه تایید کړئ.',
            )
          : retry
          ? t(
              'Retry the original saved request without changing its key or data.',
              'درخواست اصلی را بدون تغییر دوباره ارسال کنید.',
              'اصلي غوښتنه پرته له بدلون بیا واستوئ.',
            )
          : t(
              'Review the selected branch, quantities and financial amounts before posting.',
              'شعبه، مقدار و مبالغ را قبل از ثبت بررسی کنید.',
              'له ثبت مخکې څانګه، مقدار او مالي مبلغ وګورئ.',
            ),
    );
    if (!mounted || !confirmed || _locked) return;
    setState(() {
      _busy = true;
      _message = null;
    });
    try {
      final result = retry
          ? await widget.journal.retry(allowScopeChange: changed)
          : await widget.journal.submit(
              type: _type!,
              branch: widget.branch,
              location: widget.location,
              details: _payload(),
            );
      if (!mounted) return;
      if (result.accepted) {
        _reset(null);
        setState(
          () => _message = t(
            'Confirmed and recorded. Refresh stock and reports.',
            'تایید و ثبت شد. موجودی و گزارش‌ها را تازه کنید.',
            'تایید او ثبت شو. ذخیره او راپورونه تازه کړئ.',
          ),
        );
      } else {
        setState(
          () => _message = t(
            'Rejected. Original request retained for review.',
            'رد شد. درخواست اصلی برای بررسی حفظ شد.',
            'رد شوه. اصلي غوښتنه د بیاکتنې لپاره ساتل شوې ده.',
          ),
        );
      }
    } catch (_) {
      if (mounted) {
        setState(
          () => _message = t(
            'Not confirmed. Review the form or retry the retained request.',
            'تایید نشد. فرم را بررسی کنید یا درخواست حفظ‌شده را دوباره ارسال کنید.',
            'تایید نه شوه. فورمه وګورئ یا ساتل شوې غوښتنه بیا واستوئ.',
          ),
        );
      }
    } finally {
      if (mounted) {
        widget.onChanged();
        await _loadPending();
        if (mounted) setState(() => _busy = false);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final type = _type;
    final purchase = type == MobileBranchCommandType.createPurchase;
    final receipt = type == MobileBranchCommandType.captureReceipt;
    final checkout = type == MobileBranchCommandType.checkout;
    final returning = type == MobileBranchCommandType.returnSale;
    final payment =
        type == MobileBranchCommandType.customerPayment ||
        type == MobileBranchCommandType.supplierPayment;
    final stock =
        type == MobileBranchCommandType.adjustInventory ||
        type == MobileBranchCommandType.expiredWriteOff;
    final supplierCredit = type == MobileBranchCommandType.supplierCredit;
    final invoice = type == MobileBranchCommandType.postInvoice;
    final postReceipt = type == MobileBranchCommandType.postReceipt;
    final transition = type == MobileBranchCommandType.transitionPurchase;
    final options = MobileBranchCommandType.values.where(_allowed).toList();
    if (options.isEmpty && _pending == null && _ready) {
      return const SizedBox.shrink();
    }
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              t('Branch operations', 'عملیات شعبه', 'د څانګې عملیات'),
              style: Theme.of(context).textTheme.titleMedium,
            ),
            if (_busy || !_ready) const LinearProgressIndicator(),
            if (_message != null) Text(_message!),
            if (_pending != null) ...[
              Text(
                t(
                  'An original request is retained. Do not recreate it.',
                  'درخواست اصلی حفظ شده است. آن را دوباره ایجاد نکنید.',
                  'اصلي غوښتنه ساتل شوې ده. بیا یې مه جوړوئ.',
                ),
              ),
              Text(
                _pending!['key'].toString(),
                style: Theme.of(context).textTheme.bodySmall,
              ),
              if (_pending!['can_retry'] == true) ...[
                for (final field in [
                  'branch',
                  'location',
                  'amount',
                  'quantity',
                  'line_count',
                ])
                  if (_pending![field] != null)
                    Text(
                      '${field == 'branch'
                          ? t('Branch', 'شعبه', 'څانګه')
                          : field == 'location'
                          ? t('Location', 'موقعیت', 'ځای')
                          : field == 'amount'
                          ? t('Amount', 'مبلغ', 'مبلغ')
                          : field == 'quantity'
                          ? t('Quantity', 'مقدار', 'مقدار')
                          : t('Lines', 'اقلام', 'توکي')}: ${_pending![field]}',
                    ),
              ] else
                Text(
                  t(
                    'Original authority is unavailable. Contact an administrator; the original key is retained.',
                    'دسترسی اصلی موجود نیست. با مدیر تماس بگیرید؛ کلید اصلی حفظ شده است.',
                    'اصلي واک نشته. له مدیر سره اړیکه ونیسئ؛ اصلي کیلي ساتل شوې ده.',
                  ),
                ),
              OutlinedButton(
                onPressed: _locked || _pending!['can_retry'] != true
                    ? null
                    : () => _send(retry: true),
                child: Text(
                  t(
                    'Review and retry original',
                    'بررسی و ارسال دوباره درخواست اصلی',
                    'اصلي غوښتنه وګورئ او بیا واستوئ',
                  ),
                ),
              ),
            ] else if (_ready) ...[
              DropdownButtonFormField<MobileBranchCommandType>(
                key: ValueKey((_type, _form)),
                initialValue: type,
                isExpanded: true,
                decoration: InputDecoration(
                  labelText: t('Operation', 'عملیات', 'عملیات'),
                ),
                items: options
                    .map(
                      (v) => DropdownMenuItem(
                        value: v,
                        child: Text(_label(v), overflow: TextOverflow.ellipsis),
                      ),
                    )
                    .toList(),
                onChanged: _locked ? null : _reset,
              ),
              if (type != null) ...[
                if (purchase)
                  _pick(
                    'supplier',
                    'suppliers',
                    t('Supplier', 'تأمین‌کننده', 'عرضه کوونکی'),
                  ),
                if (receipt || invoice || transition)
                  _pick(
                    'order',
                    'orders',
                    t('Purchase order', 'سفارش خرید', 'د پیرود امر'),
                    details: receipt,
                  ),
                if (postReceipt || invoice)
                  _pick(
                    'receipt',
                    'receipts',
                    t('Goods receipt', 'رسید اجناس', 'د توکو رسید'),
                    dependency: _id('order'),
                    filter: invoice
                        ? (row) =>
                              row['purchase_order_id'] == _id('order') &&
                              row['status'] == 'posted'
                        : null,
                  ),
                if (transition)
                  _select(
                    t('Order action', 'عملیات سفارش', 'د امر عملیات'),
                    _operation,
                    [
                      if (widget.scope.permissions.contains(
                        'purchases.manage',
                      )) ...[
                        'submit',
                        'cancel',
                      ],
                      if (widget.scope.permissions.contains(
                        'purchases.approve',
                      ))
                        'approve',
                    ],
                    (v) => setState(() => _operation = v),
                    display: _operationLabel,
                  ),
                if (invoice) ...[
                  Text(
                    '${t("Order total", "مجموع سفارش", "د امر ټول مبلغ")}: ${_property("order", "grand_total")} AFN',
                  ),
                  _input(
                    'invoice_number',
                    t(
                      'Supplier invoice number',
                      'شماره بل تأمین‌کننده',
                      'د عرضه کوونکي بل شمېره',
                    ),
                  ),
                ],
                if (returning ||
                    type == MobileBranchCommandType.customerPayment)
                  _pick(
                    'sale',
                    'sales',
                    t('Original sale', 'فروش اصلی', 'اصلي پلور'),
                    details: returning,
                  ),
                if (supplierCredit ||
                    type == MobileBranchCommandType.supplierPayment)
                  _pick(
                    'invoice',
                    'invoices',
                    t('Supplier invoice', 'بل تأمین‌کننده', 'د عرضه کوونکي بل'),
                  ),
                if (stock || supplierCredit)
                  _pick(
                    'batch',
                    'batches',
                    t('Original batch', 'بچ اصلی', 'اصلي بچ'),
                    dependency: _id('invoice'),
                    filter: supplierCredit
                        ? (row) =>
                              row['goods_receipt_id'] ==
                                  _property('invoice', 'goods_receipt_id') &&
                              row['supplier_id'] ==
                                  _property('invoice', 'supplier_id')
                        : null,
                  ),
                if (stock || supplierCredit)
                  Text(
                    '${t("Available quantity", "موجودی قابل دسترس", "شته مقدار")}: ${_property("batch", "available_quantity")}',
                  ),
                if (type == MobileBranchCommandType.adjustInventory) ...[
                  _input(
                    'delta',
                    t(
                      'Quantity change (+ / -)',
                      'تغییر مقدار (+ / -)',
                      'د مقدار بدلون (+ / -)',
                    ),
                    number: true,
                  ),
                  _select(
                    t('Reason code', 'نوع دلیل', 'د دلیل ډول'),
                    _reasonCode,
                    [
                      'count_correction',
                      'damage',
                      'wastage',
                      'found_stock',
                      'other',
                    ],
                    (v) => setState(() => _reasonCode = v),
                    display: _reasonLabel,
                  ),
                ],
                if (supplierCredit)
                  _input(
                    'quantity',
                    t('Return quantity', 'مقدار برگشت', 'د بېرته ورکولو مقدار'),
                    number: true,
                  ),
                if (stock || supplierCredit || returning)
                  _input('reason', t('Reason', 'دلیل', 'دلیل')),
                if (checkout)
                  _pick(
                    'customer',
                    'customers',
                    t(
                      'Customer (required for credit)',
                      'مشتری (برای قرض الزامی)',
                      'پېرودونکی (د پور لپاره اړین)',
                    ),
                    optional: true,
                  ),
                if (purchase || receipt || returning || checkout) ...[
                  const Divider(),
                  if (purchase || checkout)
                    _pick('medicine', 'medicines', t('Medicine', 'دوا', 'درمل'))
                  else
                    _sourceLine(),
                  _input(
                    'quantity',
                    t('Quantity', 'مقدار', 'مقدار'),
                    number: true,
                  ),
                  if (purchase || receipt)
                    _input(
                      'cost',
                      t('Unit cost', 'قیمت خرید واحد', 'د واحد پیرود بیه'),
                      number: true,
                    ),
                  if (purchase) ...[
                    _input(
                      'discount',
                      t(
                        'Discount (optional)',
                        'تخفیف (اختیاری)',
                        'تخفیف (اختیاري)',
                      ),
                      number: true,
                    ),
                    _input(
                      'landed',
                      t(
                        'Landed cost (optional)',
                        'هزینه اضافی (اختیاری)',
                        'اضافي لګښت (اختیاري)',
                      ),
                      number: true,
                    ),
                  ],
                  if (receipt) ...[
                    _input(
                      'bonus',
                      t('Bonus quantity', 'مقدار جایزه', 'اضافي مقدار'),
                      number: true,
                    ),
                    _input(
                      'sale_price',
                      t('Sale price', 'قیمت فروش', 'د پلور بیه'),
                      number: true,
                    ),
                    _input(
                      'batch_number',
                      t('Batch number', 'شماره بچ', 'د بچ شمېره'),
                    ),
                    _input(
                      'expiry',
                      t('Expiry date', 'تاریخ انقضا', 'د ختمېدو نېټه'),
                      hint: 'YYYY-MM-DD',
                    ),
                    _input(
                      'manufactured',
                      t(
                        'Manufacture date (optional)',
                        'تاریخ تولید (اختیاری)',
                        'د تولید نېټه (اختیاري)',
                      ),
                      hint: 'YYYY-MM-DD',
                    ),
                  ],
                  OutlinedButton(
                    onPressed: _locked ? null : _addLine,
                    child: Text(t('Add line', 'افزودن قلم', 'کرښه زیاتول')),
                  ),
                  for (final entry in _lines.asMap().entries)
                    ListTile(
                      dense: true,
                      title: Text(
                        '${t("Line", "قلم", "کرښه")} ${entry.key + 1}',
                      ),
                      subtitle: Text(
                        '${entry.value["quantity"] ?? entry.value["ordered_quantity"] ?? entry.value["received_quantity"]}',
                      ),
                      trailing: IconButton(
                        onPressed: _locked
                            ? null
                            : () => setState(() => _lines.removeAt(entry.key)),
                        icon: const Icon(Icons.remove_circle_outline),
                      ),
                    ),
                ],
                if (checkout) ...[
                  _input(
                    'expected_total',
                    t(
                      'Reviewed sale total (AFN)',
                      'مجموع تاییدشده فروش (افغانی)',
                      'د پلور تایید شوی ټول مبلغ (افغانۍ)',
                    ),
                    number: true,
                  ),
                  _input(
                    'prescription',
                    t('Prescription reference', 'شماره نسخه', 'د نسخې شمېره'),
                  ),
                ],
                if (payment || returning || checkout) ...[
                  const Divider(),
                  if (payment || returning)
                    Text(
                      '${t("Outstanding balance", "باقی حساب", "پاتې حساب")}: ${type == MobileBranchCommandType.supplierPayment ? _property("invoice", "balance_due") : _property("sale", "due_total")} AFN',
                    ),
                  _select(
                    t(
                      'Payment / refund method',
                      'روش پرداخت / برگشت',
                      'د تادیې / بېرته ورکولو طریقه',
                    ),
                    _method,
                    type == MobileBranchCommandType.supplierPayment
                        ? ['cash', 'bank', 'hawala', 'other']
                        : type == MobileBranchCommandType.customerPayment
                        ? ['cash', 'bank', 'mobile']
                        : ['cash', 'bank', 'mobile', 'credit'],
                    (v) => setState(() => _method = v),
                    display: _methodLabel,
                  ),
                  _input(
                    'amount',
                    t('Amount (AFN)', 'مبلغ (افغانی)', 'مبلغ (افغانۍ)'),
                    number: true,
                  ),
                  _input(
                    'reference',
                    t(
                      'Reference (optional)',
                      'مرجع (اختیاری)',
                      'مرجع (اختیاري)',
                    ),
                  ),
                  if (returning || checkout) ...[
                    OutlinedButton(
                      onPressed: _locked ? null : _addPayment,
                      child: Text(
                        t(
                          'Add payment / refund',
                          'افزودن پرداخت / برگشت',
                          'تادیه / بېرته ورکول زیاتول',
                        ),
                      ),
                    ),
                    for (final entry in _settlements.asMap().entries)
                      ListTile(
                        dense: true,
                        title: Text(
                          _methodLabel(entry.value['method'] as String),
                        ),
                        subtitle: Text('${entry.value["amount"]} AFN'),
                        trailing: IconButton(
                          onPressed: _locked
                              ? null
                              : () => setState(
                                  () => _settlements.removeAt(entry.key),
                                ),
                          icon: const Icon(Icons.remove_circle_outline),
                        ),
                      ),
                  ],
                ],
                if (_day != null)
                  Text(
                    '${t("Server business date", "تاریخ کاری سرور", "د سرور کاري نېټه")}: $_day',
                  ),
                const SizedBox(height: 12),
                FilledButton(
                  onPressed: _locked ? null : () => _send(),
                  child: Text(
                    t('Review and post', 'بررسی و ثبت', 'وګورئ او ثبت کړئ'),
                  ),
                ),
              ],
            ],
          ],
        ),
      ),
    );
  }
}

class _ReferencePicker extends StatefulWidget {
  const _ReferencePicker({
    required this.kind,
    required this.label,
    required this.load,
    required this.disabled,
    required this.details,
    required this.optional,
    required this.onDay,
    required this.onSelected,
    this.filter,
    super.key,
  });
  final String kind, label;
  final BranchReferenceLoader load;
  final bool disabled, details, optional;
  final ValueChanged<String> onDay;
  final ValueChanged<Map<String, dynamic>?> onSelected;
  final bool Function(Map<String, dynamic>)? filter;
  @override
  State<_ReferencePicker> createState() => _ReferencePickerState();
}

class _ReferencePickerState extends State<_ReferencePicker> {
  final _query = TextEditingController();
  final _rows = <Map<String, dynamic>>[];
  String? _selected, _next, _error;
  bool _loading = false;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  @override
  void dispose() {
    _query.dispose();
    super.dispose();
  }

  String _label(Map<String, dynamic> row) {
    final name =
        row['name'] ??
        row['brand_name'] ??
        row['number'] ??
        row['receipt_number'] ??
        row['invoice_number'] ??
        row['sale_number'] ??
        row['batch_number'] ??
        row['id'];
    return '$name${row["status"] == null ? "" : " · ${row["status"]}"}${row["available_quantity"] == null ? "" : " · ${row["available_quantity"]}"}';
  }

  Future<void> _fetch({bool more = false}) async {
    if (_loading || widget.disabled) return;
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final result = await widget.load(
        widget.kind,
        after: more ? _next : null,
        query: _query.text,
      );
      if (!mounted) return;
      final rows = (result['rows'] as List).cast<Map<String, dynamic>>();
      setState(() {
        if (!more) {
          _rows.clear();
          _selected = null;
        }
        for (final row in rows) {
          if (!_rows.any((r) => r['id'] == row['id'])) _rows.add(row);
        }
        _next = result['next'] as String?;
      });
      if (!more) widget.onSelected(null);
      widget.onDay(result['business_date'] as String);
    } catch (_) {
      if (mounted) {
        setState(
          () => _error = t(
            'Could not load authorized records.',
            'خواندن معلومات مجاز ممکن نیست.',
            'اجازه لرونکي معلومات ونه لوستل شول.',
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  Future<void> _choose(String? id) async {
    if (id == null || widget.disabled || _loading) return;
    setState(() {
      _selected = id;
      _error = null;
      _loading = widget.details;
    });
    try {
      final Map<String, dynamic> row;
      if (widget.details) {
        final result = await widget.load(widget.kind, id: id);
        final rows = (result['rows'] as List).cast<Map<String, dynamic>>();
        if (rows.length != 1 || rows.single['id'] != id) {
          throw const FormatException('Reference changed.');
        }
        row = rows.single;
        if (!mounted) return;
        widget.onDay(result['business_date'] as String);
      } else {
        row = _rows.singleWhere((r) => r['id'] == id);
      }
      if (mounted) widget.onSelected(row);
    } catch (_) {
      if (mounted) {
        setState(() => _selected = null);
        widget.onSelected(null);
      }
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final rows = _rows.where(widget.filter ?? (_) => true).toList();
    final disabled = widget.disabled || _loading;
    return Padding(
      padding: const EdgeInsets.only(top: 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(widget.label, style: Theme.of(context).textTheme.labelLarge),
          Row(
            children: [
              Expanded(
                child: TextField(
                  controller: _query,
                  enabled: !disabled,
                  decoration: InputDecoration(
                    labelText: t('Search', 'جستجو', 'لټون'),
                  ),
                  onSubmitted: (_) => unawaited(_fetch()),
                ),
              ),
              IconButton(
                onPressed: disabled ? null : () => _fetch(),
                icon: const Icon(Icons.search),
                tooltip: t('Load records', 'خواندن معلومات', 'معلومات ولولئ'),
              ),
            ],
          ),
          if (_loading) const LinearProgressIndicator(),
          if (_error != null) Text(_error!),
          DropdownButtonFormField<String>(
            key: ValueKey((_selected, rows.length)),
            initialValue: rows.any((r) => r['id'] == _selected)
                ? _selected
                : null,
            isExpanded: true,
            items: rows
                .map(
                  (r) => DropdownMenuItem(
                    value: r['id'] as String,
                    child: Text(_label(r), overflow: TextOverflow.ellipsis),
                  ),
                )
                .toList(),
            onChanged: disabled ? null : _choose,
            decoration: InputDecoration(labelText: widget.label),
          ),
          if (_next != null)
            TextButton(
              onPressed: disabled ? null : () => _fetch(more: true),
              child: Text(t('Load more', 'بیشتر', 'نور')),
            ),
          if (widget.optional && _selected != null)
            TextButton(
              onPressed: disabled
                  ? null
                  : () {
                      setState(() => _selected = null);
                      widget.onSelected(null);
                    },
              child: Text(
                t('Clear selection', 'پاک کردن انتخاب', 'ټاکنه پاکه کړئ'),
              ),
            ),
        ],
      ),
    );
  }
}
