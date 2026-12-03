import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_review.dart';
import 'package:businessos_pharmacy/features/medicines/domain/offline_medicine_text_parser.dart';
import 'package:flutter/material.dart';

/// Review-only UI. It does not create medicines or change inventory.
class MedicineScanReviewPanel extends StatefulWidget {
  const MedicineScanReviewPanel({
    required this.draft,
    required this.onConfirmed,
    super.key,
  });

  final MedicineScanDraft draft;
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
    _brand.addListener(_refreshBrandValidation);
  }

  void _refreshBrandValidation() {
    setState(() {});
  }

  @override
  void dispose() {
    _brand.removeListener(_refreshBrandValidation);
    for (final controller in [_brand, _generic, _strength, _dosage, _barcode]) {
      controller.dispose();
    }
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final ModuleStrings strings = ModuleStrings.of(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(strings.reviewScannedDetails),
        const SizedBox(height: 8),
        TextField(
          controller: _brand,
          decoration: InputDecoration(labelText: strings.brandNameRequired),
        ),
        TextField(
          controller: _generic,
          decoration: InputDecoration(labelText: strings.genericName),
        ),
        TextField(
          controller: _strength,
          decoration: InputDecoration(labelText: strings.strength),
        ),
        TextField(
          controller: _dosage,
          decoration: InputDecoration(labelText: strings.dosageForm),
        ),
        TextField(
          controller: _barcode,
          decoration: InputDecoration(labelText: strings.barcode),
        ),
        if (widget.draft.batchNumber != null || widget.draft.expiresAt != null)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 8),
            child: Text(
              strings.batchExpiryReceivingNote,
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ),
        ExpansionTile(
          title: Text(strings.recognizedSourceText),
          children: [SelectableText(widget.draft.sourceText)],
        ),
        CheckboxListTile(
          value: _confirmed,
          onChanged: (value) => setState(() => _confirmed = value ?? false),
          title: Text(strings.confirmLabelDetails),
        ),
        FilledButton(
          onPressed: !_confirmed || _brand.text.trim().isEmpty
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
          child: Text(strings.useReviewedDetails),
        ),
      ],
    );
  }
}
