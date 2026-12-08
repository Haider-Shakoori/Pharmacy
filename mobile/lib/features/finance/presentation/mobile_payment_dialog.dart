import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';

class MobilePaymentDialog extends StatefulWidget {
  const MobilePaymentDialog({
    required this.supplier,
    required this.invoice,
    required this.currency,
    required this.due,
    required this.businessDate,
    required this.locations,
    required this.enqueue,
    super.key,
  });
  final bool supplier;
  final String invoice, currency, businessDate;
  final FixedDecimal due;
  final Map<String, String> locations;
  final Future<void> Function(
    String amount,
    String method,
    String? location,
    String? reference,
  )
  enqueue;
  @override
  State<MobilePaymentDialog> createState() => _MobilePaymentDialogState();
}

class _MobilePaymentDialogState extends State<MobilePaymentDialog> {
  late final amount = TextEditingController(text: widget.due.compact);
  final reference = TextEditingController();
  String method = 'cash';
  String? location, error;
  bool confirmed = false, busy = false;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  @override
  void dispose() {
    amount.dispose();
    reference.dispose();
    super.dispose();
  }

  Future<void> submit() async {
    if (busy || !confirmed) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      await widget.enqueue(
        amount.text,
        method,
        location,
        reference.text.trim(),
      );
      if (mounted) Navigator.pop(context, true);
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => PopScope(
    canPop: !busy,
    child: AlertDialog(
      title: Text(
        t('Queue payment request', 'درخواست ثبت پرداخت', 'د تادیې غوښتنه'),
      ),
      content: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text(
              '${widget.invoice} · ${widget.currency} ${widget.due.compact}',
            ),
            Text(
              '${t('Pharmacy business day', 'روز کاری دواخانه', 'د درملتون کاري ورځ')}: ${widget.businessDate}',
            ),
            Text(
              t(
                'This does not collect or post money. Synchronize today and confirm acceptance before issuing a receipt.',
                'این درخواست به معنای دریافت یا ثبت پول نیست. امروز همگام کنید و قبل از صدور رسید تأیید را بررسی کنید.',
                'دا د پیسو ترلاسه کول یا ثبت نه دي. نن همغږي او د رسید مخکې تایید وګورئ.',
              ),
            ),
            TextField(
              controller: amount,
              enabled: !busy,
              keyboardType: const TextInputType.numberWithOptions(
                decimal: true,
              ),
              decoration: InputDecoration(
                labelText: t('Amount', 'مبلغ', 'اندازه'),
              ),
              onChanged: (_) => setState(() => confirmed = false),
            ),
            DropdownButtonFormField<String>(
              initialValue: method,
              isExpanded: true,
              decoration: InputDecoration(
                labelText: t('Method', 'روش', 'طریقه'),
              ),
              items: [
                for (final m
                    in (widget.supplier
                        ? ['cash', 'bank', 'hawala', 'other']
                        : ['cash', 'bank', 'mobile']))
                  DropdownMenuItem(
                    value: m,
                    child: Text(switch (m) {
                      'cash' => t('Cash', 'نقد', 'نغدي'),
                      'bank' => t('Bank', 'بانک', 'بانک'),
                      'mobile' => t(
                        'Mobile money',
                        'پول موبایل',
                        'موبایلي پیسې',
                      ),
                      'hawala' => t('Hawala', 'حواله', 'حواله'),
                      _ => t('Other', 'دیگر', 'نور'),
                    }),
                  ),
              ],
              onChanged: busy
                  ? null
                  : (v) => setState(() {
                      method = v ?? 'cash';
                      confirmed = false;
                    }),
            ),
            if (widget.supplier)
              DropdownButtonFormField<String>(
                initialValue: location,
                isExpanded: true,
                decoration: InputDecoration(
                  labelText: t('Stock location', 'محل ذخیره', 'د زېرمې ځای'),
                ),
                items: [
                  for (final e in widget.locations.entries)
                    DropdownMenuItem(
                      value: e.key,
                      child: Text(e.value, overflow: TextOverflow.ellipsis),
                    ),
                ],
                onChanged: busy
                    ? null
                    : (v) => setState(() {
                        location = v;
                        confirmed = false;
                      }),
              ),
            TextField(
              controller: reference,
              enabled: !busy,
              maxLength: 160,
              decoration: InputDecoration(
                labelText: t(
                  'Reference (optional)',
                  'مرجع (اختیاری)',
                  'مرجع (اختیاري)',
                ),
              ),
              onChanged: (_) => setState(() => confirmed = false),
            ),
            CheckboxListTile(
              contentPadding: EdgeInsets.zero,
              value: confirmed,
              onChanged: busy
                  ? null
                  : (v) => setState(() => confirmed = v ?? false),
              title: Text(
                t(
                  'I reviewed this request',
                  'درخواست را بررسی کردم',
                  'غوښتنه مې وکتله',
                ),
              ),
            ),
            if (error != null)
              Text(
                error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
          ],
        ),
      ),
      actions: [
        TextButton(
          onPressed: busy ? null : () => Navigator.pop(context, false),
          child: Text(MaterialLocalizations.of(context).cancelButtonLabel),
        ),
        FilledButton(
          onPressed: busy || !confirmed || (widget.supplier && location == null)
              ? null
              : submit,
          child: Text(
            t('Queue request', 'ثبت درخواست در صف', 'غوښتنه کتار ته واچوئ'),
          ),
        ),
      ],
    ),
  );
}
