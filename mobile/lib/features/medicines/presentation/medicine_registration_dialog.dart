import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_registration_api.dart';
import 'package:businessos_pharmacy/features/medicines/data/medicine_registration_submission.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_fields.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_form_state.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_handoff.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';
import 'package:http/http.dart' as http;

class MedicineRegistrationDialog extends StatefulWidget {
  const MedicineRegistrationDialog({
    required this.handoff,
    required this.registration,
    this.queueOffline,
    super.key,
  });

  final MedicineRegistrationHandoff handoff;
  final MobileRegistration registration;
  final Future<String> Function(MedicineRegistrationFormState form)?
  queueOffline;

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
        enabled: !_submitting,
        onChanged: (_) {
          if (_approved) setState(() => _approved = false);
        },
        decoration: InputDecoration(labelText: label),
        validator: (value) {
          if (value == null || value.trim().isEmpty) {
            return medicineText(context, 'Required', 'ضروری', 'اړین');
          }
          if (controller == _units || controller == _reorder) {
            final number = double.tryParse(value.trim());
            if (number == null ||
                !number.isFinite ||
                (controller == _units && (number <= 0 || number > 99999999)) ||
                (controller == _reorder &&
                    (number < 0 || number > 999999999))) {
              return medicineText(
                context,
                'Enter a valid number',
                'عدد معتبر وارد کنید',
                'سمه شمېره ولیکئ',
              );
            }
          }
          return null;
        },
      ),
    );
  }

  Future<void> _submit({bool offline = false}) async {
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
      if (offline) {
        final key = await widget.queueOffline!(form);
        if (mounted) Navigator.of(context).pop("queued:$key");
        return;
      }
      final id = await MedicineRegistrationSubmission(
        MedicineRegistrationApi(
          environment: AppEnvironment.current,
          client: client,
        ),
      ).submit(registration: widget.registration, form: form);
      if (mounted) Navigator.of(context).pop(id);
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text('Registration failed: $error')));
      }
    } finally {
      client.close();
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return PopScope(
      canPop: !_submitting,
      child: AlertDialog(
        title: Text(
          medicineText(context, 'Register medicine', 'ثبت دوا', 'درمل ثبت کړئ'),
        ),
        content: SizedBox(
          width: 440,
          child: SingleChildScrollView(
            child: Form(
              key: _key,
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    '${medicineText(context, 'Reviewed', 'بررسی شده', 'کتل شوی')}: ${widget.handoff.brandName}',
                  ),
                  _field(
                    medicineText(
                      context,
                      'Medicine code',
                      'کود دوا',
                      'د درملو کوډ',
                    ),
                    _code,
                  ),
                  _field(
                    medicineText(
                      context,
                      'Purchase unit',
                      'واحد خرید',
                      'د پېر واحد',
                    ),
                    _purchase,
                  ),
                  _field(
                    medicineText(
                      context,
                      'Sale unit',
                      'واحد فروش',
                      'د پلور واحد',
                    ),
                    _sale,
                  ),
                  _field(
                    medicineText(
                      context,
                      'Units per purchase unit',
                      'تعداد در واحد خرید',
                      'په پېر واحد کې شمېر',
                    ),
                    _units,
                  ),
                  _field(
                    medicineText(
                      context,
                      'Reorder level',
                      'حد سفارش مجدد',
                      'د بیا پېر حد',
                    ),
                    _reorder,
                  ),
                  SwitchListTile(
                    title: Text(
                      medicineText(
                        context,
                        'Prescription required',
                        'نسخه ضروری است',
                        'نسخه اړینه ده',
                      ),
                    ),
                    value: _prescription,
                    onChanged: _submitting
                        ? null
                        : (value) => setState(() {
                            _prescription = value;
                            _approved = false;
                          }),
                  ),
                  SwitchListTile(
                    title: Text(
                      medicineText(
                        context,
                        'Batch tracking',
                        'تعقیب بچ',
                        'د بستې تعقیب',
                      ),
                    ),
                    value: _batch,
                    onChanged: _submitting
                        ? null
                        : (value) => setState(() {
                            _batch = value;
                            _approved = false;
                          }),
                  ),
                  SwitchListTile(
                    title: Text(
                      medicineText(
                        context,
                        'Expiry tracking',
                        'تعقیب انقضا',
                        'د پای نېټې تعقیب',
                      ),
                    ),
                    value: _expiry,
                    onChanged: _submitting
                        ? null
                        : (value) => setState(() {
                            _expiry = value;
                            _approved = false;
                          }),
                  ),
                  CheckboxListTile(
                    title: Text(
                      medicineText(
                        context,
                        'I approve this medicine registration',
                        'ثبت این دوا را تأیید می‌کنم',
                        'د دې درملو ثبت تاییدوم',
                      ),
                    ),
                    value: _approved,
                    onChanged: _submitting
                        ? null
                        : (value) => setState(() => _approved = value ?? false),
                  ),
                ],
              ),
            ),
          ),
        ),
        actions: [
          TextButton(
            onPressed: _submitting ? null : () => Navigator.of(context).pop(),
            child: Text(medicineText(context, 'Cancel', 'لغو', 'لغوه')),
          ),
          if (widget.queueOffline != null)
            OutlinedButton(
              onPressed: _submitting || !_approved
                  ? null
                  : () => _submit(offline: true),
              child: Text(
                medicineText(
                  context,
                  'Queue offline request',
                  'درخواست آفلاین',
                  'افلاین غوښتنه',
                ),
              ),
            ),
          FilledButton(
            onPressed: _submitting || !_approved ? null : () => _submit(),
            child: Text(
              _submitting
                  ? medicineText(
                      context,
                      'Registering…',
                      'در حال ثبت…',
                      'ثبتېږي…',
                    )
                  : medicineText(context, 'Register', 'ثبت', 'ثبت'),
            ),
          ),
        ],
      ),
    );
  }
}
