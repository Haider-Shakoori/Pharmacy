import 'package:businessos_pharmacy/core/widgets/medicine_barcode_scanner.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_review.dart';
import 'package:businessos_pharmacy/features/medicines/domain/offline_medicine_text_parser.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';

/// Review-only UI. It does not create medicines or change inventory.
class MedicineScanReviewPanel extends StatefulWidget {
  const MedicineScanReviewPanel({
    required this.draft,
    required this.onConfirmed,
    this.enabled = true,
    super.key,
  });

  final MedicineScanDraft draft;
  final bool enabled;
  final ValueChanged<ReviewedMedicineScan> onConfirmed;

  @override
  State<MedicineScanReviewPanel> createState() =>
      _MedicineScanReviewPanelState();
}

class _MedicineScanReviewPanelState extends State<MedicineScanReviewPanel> {
  late final TextEditingController _brand;
  late final TextEditingController _generic;
  late final TextEditingController _strength;
  late final TextEditingController _dosage;
  late final TextEditingController _barcode;
  bool _confirmed = false;

  @override
  void initState() {
    super.initState();
    _brand = TextEditingController(text: widget.draft.brandName);
    _generic = TextEditingController(text: widget.draft.genericName);
    _strength = TextEditingController(text: widget.draft.strength);
    _dosage = TextEditingController(text: widget.draft.dosageForm);
    _barcode = TextEditingController(text: widget.draft.barcode);
    for (final controller in [_brand, _generic, _strength, _dosage, _barcode]) {
      controller.addListener(_refreshBrandValidation);
    }
  }

  void _refreshBrandValidation() {
    setState(() => _confirmed = false);
  }

  @override
  void dispose() {
    for (final controller in [_brand, _generic, _strength, _dosage, _barcode]) {
      controller.removeListener(_refreshBrandValidation);
      controller.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          medicineText(
            context,
            'Review scanned medicine details',
            'بررسی معلومات دوا',
            'د درملو معلومات وڅېړئ',
          ),
        ),
        const SizedBox(height: 8),
        TextField(
          controller: _brand,
          enabled: widget.enabled,
          decoration: InputDecoration(
            labelText: medicineText(
              context,
              'Brand name *',
              'نام تجارتی *',
              'سوداګریز نوم *',
            ),
          ),
        ),
        TextField(
          controller: _generic,
          enabled: widget.enabled,
          decoration: InputDecoration(
            labelText: medicineText(
              context,
              'Generic name',
              'نام جنریک',
              'جنریک نوم',
            ),
          ),
        ),
        TextField(
          controller: _strength,
          enabled: widget.enabled,
          decoration: InputDecoration(
            labelText: medicineText(context, 'Strength', 'قوت', 'قوت'),
          ),
        ),
        TextField(
          controller: _dosage,
          enabled: widget.enabled,
          decoration: InputDecoration(
            labelText: medicineText(
              context,
              'Dosage form',
              'شکل دوا',
              'د درملو بڼه',
            ),
          ),
        ),
        TextField(
          controller: _barcode,
          enabled: widget.enabled,
          decoration: InputDecoration(
            suffixIcon: IconButton(
              tooltip: medicineText(
                context,
                'Scan barcode',
                'اسکن بارکود',
                'بارکوډ سکن کړئ',
              ),
              icon: const Icon(Icons.qr_code_scanner),
              onPressed: !widget.enabled
                  ? null
                  : () async {
                      final value = await Navigator.of(context).push<String>(
                        MaterialPageRoute(
                          builder: (_) => const MedicineBarcodeScanner(),
                        ),
                      );
                      if (mounted && value != null && value.isNotEmpty) {
                        _barcode.text = value;
                      }
                    },
            ),
            labelText: medicineText(context, 'Barcode', 'بارکود', 'بارکوډ'),
          ),
        ),
        if (widget.draft.batchNumber != null || widget.draft.expiresAt != null)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 8),
            child: Text(
              medicineText(
                context,
                'Batch and expiry belong to stock receiving, not medicine registration.',
                'بچ و تاریخ انقضا مربوط به دریافت موجودی است، نه ثبت دوا.',
                'بسته او د پای نېټه د زېرمې ترلاسه کولو پورې اړه لري.',
              ),
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ),
        ExpansionTile(
          title: Text(
            medicineText(
              context,
              'Recognized source text',
              'متن تشخیص‌شده',
              'پېژندل شوی متن',
            ),
          ),
          children: [SelectableText(widget.draft.sourceText)],
        ),
        CheckboxListTile(
          value: _confirmed,
          onChanged: !widget.enabled
              ? null
              : (value) => setState(() => _confirmed = value ?? false),
          title: Text(
            medicineText(
              context,
              'I have checked the medicine label and details',
              'لیبل و معلومات دوا را بررسی کردم',
              'ما د درملو لیبل او معلومات وکتل',
            ),
          ),
        ),
        FilledButton(
          onPressed:
              !widget.enabled || !_confirmed || _brand.text.trim().isEmpty
              ? null
              : () {
                  final reviewed = const MedicineScanReview().confirm(
                    draft: widget.draft,
                    pharmacistConfirmed: _confirmed,
                    brandName: _brand.text,
                    genericName: _generic.text,
                    strength: _strength.text,
                    dosageForm: _dosage.text,
                    barcode: _barcode.text,
                  );
                  widget.onConfirmed(reviewed);
                },
          child: Text(
            medicineText(
              context,
              'Use reviewed details',
              'استفاده از معلومات بررسی‌شده',
              'کتل شوي معلومات وکاروئ',
            ),
          ),
        ),
      ],
    );
  }
}
