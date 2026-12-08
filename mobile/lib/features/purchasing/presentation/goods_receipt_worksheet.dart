import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/purchasing/data/goods_receipt_draft.dart';
import 'package:businessos_pharmacy/features/purchasing/data/goods_receipt_draft_store.dart';
import 'package:businessos_pharmacy/features/purchasing/data/offline_goods_receipt_queue.dart';
import 'package:flutter/material.dart';

class GoodsReceiptWorksheet extends StatefulWidget {
  const GoodsReceiptWorksheet({
    super.key,
    required this.database,
    required this.purchaseOrderId,
    required this.orderNumber,
    required this.orderStatus,
    required this.lines,
    required this.authorize,
  });
  final PharmacyDatabase database;
  final String purchaseOrderId, orderNumber, orderStatus;
  final List<dynamic> lines;
  final Future<void> Function() authorize;

  @override
  State<GoodsReceiptWorksheet> createState() => _GoodsReceiptWorksheetState();
}

class _GoodsReceiptWorksheetState extends State<GoodsReceiptWorksheet> {
  late final List<_LineInputs> inputs;
  List<String> errors = [];
  bool saving = false, loading = true, queued = false;

  @override
  void initState() {
    super.initState();
    inputs = widget.lines
        .whereType<Map<dynamic, dynamic>>()
        .map((line) => _LineInputs(line))
        .toList();
    _loadDraft();
  }

  Future<void> _loadDraft() async {
    try {
      final saved = await GoodsReceiptDraftStore(widget.database)
          .load(widget.purchaseOrderId);
      if (!mounted) return;
      for (final line in inputs) {
        final values = saved[line.data['id']?.toString() ?? ''];
        if (values == null) continue;
        for (final entry in line.fields.entries) {
          if (values.containsKey(entry.key)) {
            entry.value.text = values[entry.key]!;
          }
        }
      }
    } catch (error) {
      if (mounted) setState(() => errors = [error.toString()]);
    } finally {
      if (mounted) setState(() => loading = false);
    }
  }

  List<GoodsReceiptDraftLine> _draftLines() => [
    for (final line in inputs)
      GoodsReceiptDraftLine(
        purchaseOrderLineId: line.data['id']?.toString() ?? '',
        orderedQuantity: line.data['ordered_quantity']?.toString() ?? '0',
        previouslyReceivedQuantity:
            line.data['received_quantity']?.toString() ?? '0',
        receivedQuantity: line.fields['quantity']!.text.trim(),
        bonusQuantity: line.fields['bonus']!.text.trim(),
        unitCost: line.fields['cost']!.text.trim(),
        batchNumber: line.fields['batch']!.text.trim(),
        expiresAt: line.fields['expiry']!.text.trim(),
        manufacturedAt: line.fields['manufactured']!.text.trim(),
        salePrice: line.fields['salePrice']!.text.trim(),
        requiresBatch: line.data['batch_tracking_required'] == true,
        requiresExpiry: line.data['expiry_tracking_required'] == true,
      ),
  ];

  String _t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);

  Future<void> _saveDraft() async {
    if (saving || loading || queued) return;
    setState(() {
      saving = true;
      errors = [];
    });
    try {
      await GoodsReceiptDraftStore(widget.database)
          .save(widget.purchaseOrderId, {
            for (final line in inputs)
              if ((line.data['id']?.toString() ?? '').isNotEmpty)
                line.data['id'].toString(): {
                  for (final f in line.fields.entries) f.key: f.value.text,
                },
          });
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              _t(
                'Receiving draft saved on this device.',
                'پیش‌نویس دریافت در دستگاه ذخیره شد.',
                'د ترلاسه کولو مسوده په وسیله کې خوندي شوه.',
              ),
            ),
          ),
        );
      }
    } catch (error) {
      if (mounted) setState(() => errors = [error.toString()]);
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  Future<void> _queueReceipt() async {
    if (saving || loading || queued) return;
    final drafts = _draftLines();
    final validation = GoodsReceiptDraftValidator.validate(
      drafts,
      orderStatus: widget.orderStatus,
    );
    if (validation.isNotEmpty) {
      setState(() => errors = validation);
      return;
    }
    setState(() {
      saving = true;
      errors = [];
    });
    try {
      await widget.authorize();
      await OfflineGoodsReceiptQueue(widget.database).enqueue(
        purchaseOrderId: widget.purchaseOrderId,
        orderStatus: widget.orderStatus,
        lines: drafts,
        receivedAt: DateTime.now(),
        requireCachedOrder: true,
      );
      // Queue insertion, guard and draft cleanup committed together.
      if (mounted) setState(() => queued = true);
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            _t(
              'Receipt queued. Stock changes after server posting.',
              'رسید در صف قرار گرفت؛ موجودی پس از ثبت سرور تغییر می‌کند.',
              'رسید په کتار کې دی؛ زېرمه د سرور له ثبت وروسته بدلېږي.',
            ),
          ),
        ),
      );
      Navigator.of(context).pop();
    } catch (error) {
      if (mounted) setState(() => errors = [error.toString()]);
    } finally {
      if (mounted) setState(() => saving = false);
    }
  }

  @override
  void dispose() {
    for (final line in inputs) {
      for (final controller in line.fields.values) {
        controller.dispose();
      }
    }
    super.dispose();
  }

  Widget _field(
    _LineInputs line,
    String key,
    String label, {
    bool numeric = false,
  }) => Padding(
    padding: const EdgeInsets.only(top: 8),
    child: TextField(
      controller: line.fields[key],
      enabled: !saving && !loading && !queued,
      keyboardType: numeric
          ? const TextInputType.numberWithOptions(decimal: true)
          : TextInputType.text,
      decoration: InputDecoration(labelText: label),
      onChanged: (_) => setState(() => errors = []),
    ),
  );

  String _remaining(_LineInputs line) {
    try {
      return (FixedDecimal.parse(
                line.data['ordered_quantity']?.toString() ?? '0',
              ) -
              FixedDecimal.parse(
                line.data['received_quantity']?.toString() ?? '0',
              ))
          .compact;
    } on FormatException {
      return '—';
    }
  }

  String _total() {
    try {
      return _draftLines()
          .fold(
            FixedDecimal.zero,
            (sum, line) =>
                sum +
                FixedDecimal.parse(line.receivedQuantity)
                    .multiply(FixedDecimal.parse(line.unitCost)),
          )
          .compact;
    } on FormatException {
      return '—';
    }
  }

  @override
  Widget build(BuildContext context) {
    final blocked = saving || loading || queued;
    return PopScope(
      canPop: !saving,
      child: Scaffold(
        appBar: AppBar(
          title: Text(
            '${_t('Receiving', 'دریافت', 'ترلاسه کول')} · ${widget.orderNumber}',
          ),
        ),
        body: SafeArea(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Expanded(
                child: ListView(
                  padding: const EdgeInsets.all(16),
                  children: [
                    Text(
                      _t(
                        'This worksheet queues a receipt; it never posts inventory locally.',
                        'این فورم رسید را در صف قرار می‌دهد؛ موجودی محلی را ثبت نمی‌کند.',
                        'دا فورمه رسید په کتار کې ږدي؛ ځايي زېرمه نه ثبتوي.',
                      ),
                    ),
                    if (loading) const LinearProgressIndicator(),
                    for (final line in inputs)
                      DarmaltoonCard(
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Text(
                              line.data['description']?.toString() ??
                                  line.data['medicine_id']?.toString() ??
                                  '—',
                              style: Theme.of(context).textTheme.titleMedium
                                  ?.copyWith(fontWeight: FontWeight.w800),
                            ),
                            Text(
                              '${_t('Ordered', 'سفارش', 'غوښتل شوي')}: ${line.data['ordered_quantity']} · ${_t('Received', 'دریافت', 'ترلاسه شوي')}: ${line.data['received_quantity']}',
                            ),
                            Text(
                              '${_t('Remaining', 'باقی', 'پاتې')}: ${_remaining(line)}',
                            ),
                            _field(
                              line,
                              'quantity',
                              _t(
                                'Received quantity',
                                'مقدار دریافت',
                                'ترلاسه شوی شمېر',
                              ),
                              numeric: true,
                            ),
                            _field(
                              line,
                              'bonus',
                              _t('Bonus quantity', 'مقدار بونس', 'بونس شمېر'),
                              numeric: true,
                            ),
                            _field(
                              line,
                              'cost',
                              _t(
                                'Unit cost',
                                'قیمت خرید واحد',
                                'د واحد پېر بیه',
                              ),
                              numeric: true,
                            ),
                            _field(
                              line,
                              'salePrice',
                              _t(
                                'Sale price (optional)',
                                'قیمت فروش (اختیاری)',
                                'د پلور بیه (اختیاري)',
                              ),
                              numeric: true,
                            ),
                            _field(
                              line,
                              'batch',
                              _t(
                                'Batch number (optional)',
                                'شماره بچ (اختیاری)',
                                'د بستې شمېره (اختياري)',
                              ),
                            ),
                            _field(
                              line,
                              'manufactured',
                              _t(
                                'Manufacturing date (YYYY-MM-DD)',
                                'تاریخ تولید (YYYY-MM-DD)',
                                'د تولید نېټه (YYYY-MM-DD)',
                              ),
                            ),
                            _field(
                              line,
                              'expiry',
                              '${_t('Expiry date (YYYY-MM-DD)', 'تاریخ انقضا (YYYY-MM-DD)', 'د پای نېټه (YYYY-MM-DD)')}${line.data['expiry_tracking_required'] == true ? ' *' : ''}',
                            ),
                          ],
                        ),
                      ),
                    for (final error in errors)
                      Text(
                        error,
                        style: TextStyle(
                          color: Theme.of(context).colorScheme.error,
                        ),
                      ),
                  ],
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(12),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    if (errors.isNotEmpty)
                      Text(
                        errors.first,
                        maxLines: 3,
                        overflow: TextOverflow.ellipsis,
                        style: TextStyle(
                          color: Theme.of(context).colorScheme.error,
                        ),
                      ),
                    Text(
                      '${_t('Receipt cost preview (before adjustments)', 'پیش‌نمایش قیمت خرید (قبل از تعدیلات)', 'د پېر بیې مخکتنه (له تعدیلاتو مخکې)')}: ${_total()}',
                    ),
                    OutlinedButton.icon(
                      onPressed: blocked ? null : _saveDraft,
                      icon: const Icon(Icons.save_outlined),
                      label: Text(
                        _t(
                          'Save draft on device',
                          'ذخیره پیش‌نویس',
                          'مسوده خوندي کړئ',
                        ),
                      ),
                    ),
                    FilledButton.icon(
                      onPressed: blocked ? null : _queueReceipt,
                      icon: const Icon(Icons.inventory_2_outlined),
                      label: Text(
                        queued
                            ? _t('Queued', 'در صف', 'په کتار کې')
                            : _t(
                                'Queue goods receipt',
                                'ثبت رسید در صف',
                                'رسید کتار ته واچوئ',
                              ),
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _LineInputs {
  _LineInputs(this.data)
    : fields = {
        'quantity': TextEditingController(text: '0'),
        'bonus': TextEditingController(text: '0'),
        'cost': TextEditingController(
          text: data['unit_cost']?.toString() ?? '0',
        ),
        'batch': TextEditingController(),
        'expiry': TextEditingController(),
        'manufactured': TextEditingController(),
        'salePrice': TextEditingController(),
      };
  final Map<dynamic, dynamic> data;
  final Map<String, TextEditingController> fields;
}
