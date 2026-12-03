import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_registration_api.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_registration_submission.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_fields.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_form_state.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_handoff.dart';
import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;

class MedicineRegistrationDialog extends StatefulWidget {
  const MedicineRegistrationDialog({
    required this.handoff,
    required this.registration,
    super.key,
  });

  final MedicineRegistrationHandoff handoff;
  final MobileRegistration registration;

  @override
  State<MedicineRegistrationDialog> createState() =>
      _MedicineRegistrationDialogState();
}

class _MedicineRegistrationDialogState
    extends State<MedicineRegistrationDialog> {
  final _key = GlobalKey<FormState>();
  final _code = TextEditingController();
  final _purchase = TextEditingController(text: 'pack');
  final _sale = TextEditingController(text: 'unit');
  final _units = TextEditingController(text: '1');
  final _reorder = TextEditingController(text: '0');
  bool _approved = false;
  bool _prescription = false;
  bool _batch = true;
  bool _expiry = true;
  bool _submitting = false;

  @override
  void dispose() {
    for (final controller in [_code, _purchase, _sale, _units, _reorder]) {
      controller.dispose();
    }
    super.dispose();
  }

  Widget _field(String label, TextEditingController controller) {
    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: TextFormField(
        controller: controller,
        decoration: InputDecoration(labelText: label),
        validator: (value) {
          if (value == null || value.trim().isEmpty) {
            return ModuleStrings.of(context).required;
          }
          if (controller == _units || controller == _reorder) {
            final number = double.tryParse(value.trim());
            if (number == null ||
                !number.isFinite ||
                (controller == _units && (number <= 0 || number > 99999999)) ||
                (controller == _reorder &&
                    (number < 0 || number > 999999999))) {
              return ModuleStrings.of(context).enterValidNumber;
            }
          }
          return null;
        },
      ),
    );
  }

  Future<void> _submit() async {
    final ModuleStrings strings = ModuleStrings.of(context);
    if (_submitting || !_key.currentState!.validate() || !_approved) return;
    final client = http.Client();
    setState(() => _submitting = true);
    try {
      final fields = MedicineRegistrationFields(
        medicineCode: _code.text,
        purchaseUnit: _purchase.text,
        saleUnit: _sale.text,
        unitsPerPurchaseUnit: double.parse(_units.text),
        reorderLevel: double.parse(_reorder.text),
        prescriptionRequired: _prescription,
        batchTrackingRequired: _batch,
        expiryTrackingRequired: _expiry,
      );
      final form = MedicineRegistrationFormState(
        handoff: widget.handoff,
        fields: fields,
        pharmacistApproved: _approved,
      );
      final id = await MedicineRegistrationSubmission(
        MedicineRegistrationApi(
          environment: AppEnvironment.current,
          client: client,
        ),
      ).submit(registration: widget.registration, form: form);
      if (mounted) Navigator.of(context).pop(id);
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(strings.registrationFailed('$error'))),
        );
      }
    } finally {
      client.close();
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final ModuleStrings strings = ModuleStrings.of(context);
    final AppStrings appStrings = AppStrings.of(context);
    return AlertDialog(
      title: Text(strings.registerMedicine),
      content: SizedBox(
        width: 440,
        child: SingleChildScrollView(
          child: Form(
            key: _key,
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Text(strings.reviewedMedicine(widget.handoff.brandName)),
                _field(strings.medicineCode, _code),
                _field(strings.purchaseUnit, _purchase),
                _field(strings.saleUnit, _sale),
                _field(strings.unitsPerPurchaseUnit, _units),
                _field(strings.reorderLevel, _reorder),
                SwitchListTile(
                  title: Text(strings.prescriptionRequired),
                  value: _prescription,
                  onChanged: (value) => setState(() => _prescription = value),
                ),
                SwitchListTile(
                  title: Text(strings.batchTracking),
                  value: _batch,
                  onChanged: (value) => setState(() => _batch = value),
                ),
                SwitchListTile(
                  title: Text(strings.expiryTracking),
                  value: _expiry,
                  onChanged: (value) => setState(() => _expiry = value),
                ),
                CheckboxListTile(
                  title: Text(strings.approveMedicineRegistration),
                  value: _approved,
                  onChanged: (value) =>
                      setState(() => _approved = value ?? false),
                ),
              ],
            ),
          ),
        ),
      ),
      actions: [
        TextButton(
          onPressed: _submitting ? null : () => Navigator.of(context).pop(),
          child: Text(strings.cancel),
        ),
        FilledButton(
          onPressed: _submitting || !_approved ? null : _submit,
          child: Text(_submitting ? appStrings.registering : strings.register),
        ),
      ],
    );
  }
}
