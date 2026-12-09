import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/device/device_identity_service.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_credentials.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_ledger.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_license.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class StandaloneActivationPage extends ConsumerStatefulWidget {
  const StandaloneActivationPage({this.renewing, super.key});
  final MobileRegistration? renewing;
  @override
  ConsumerState<StandaloneActivationPage> createState() =>
      _StandaloneActivationPageState();
}

class _StandaloneActivationPageState
    extends ConsumerState<StandaloneActivationPage> {
  final token = TextEditingController(),
      password = TextEditingController(),
      confirm = TextEditingController();
  String? device, error;
  bool busy = false;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final identity = await ref.read(deviceIdentityServiceProvider).load();
      if (mounted) setState(() => device = identity.installationId);
    } catch (e) {
      reportAppFailure(FailureArea.authentication, e);
      if (mounted) {
        setState(() => error = failureMessage(context, classifyFailure(e)));
      }
    }
  }

  @override
  void dispose() {
    token.dispose();
    password.dispose();
    confirm.dispose();
    super.dispose();
  }

  Future<void> _activate() async {
    if (busy || device == null) return;
    setState(() => busy = true);
    try {
      if (password.text != confirm.text) {
        throw const FormatException('Passwords do not match.');
      }
      final registered = await const StandaloneLicense().verify(
        token.text,
        device!,
      );
      final existing = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      if (existing != null &&
          (!existing.standalone ||
              StandaloneLedger.identity(existing) !=
                  StandaloneLedger.identity(registered))) {
        throw StateError(
          'A different local or hybrid authority is already registered.',
        );
      }
      if (existing != null &&
          registered.leaseExpiresAt.isBefore(existing.leaseExpiresAt)) {
        throw StateError(
          'A renewal cannot shorten the existing offline license.',
        );
      }
      await StandaloneCredentials(ref.read(secureStoreProvider))
          .enroll(registered, password.text);
      final latest = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      if ((latest?.activationId) != existing?.activationId) {
        throw StateError('Registration changed.');
      }
      await ref.read(mobileRegistrationRepositoryProvider).save(registered);
      if (!mounted) return;
      ref.invalidate(mobileRegistrationProvider);
      Navigator.pop(context, true);
    } catch (e) {
      reportAppFailure(FailureArea.authentication, e);
      if (mounted) {
        setState(() => error = failureMessage(context, classifyFailure(e)));
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    appBar: AppBar(
      title: Text(t('Offline license', 'جواز آفلاین', 'افلاین جواز')),
    ),
    body: SafeArea(
      child: ListView(
        padding: const EdgeInsets.all(16),
        children: [
          const Center(child: DarmaltoonBrandMark()),
          const SizedBox(height: 12),
          Text(
            t(
              'Standalone offline pharmacy',
              'دواخانه مستقل آفلاین',
              'خپلواک افلاین درملتون',
            ),
            style: Theme.of(context).textTheme.titleLarge,
          ),
          Text(
            t(
              'Send the installation code to Darmaltoon licensing. Paste the signed device license below. This data stays on this device and never syncs to the web.',
              'کد نصب را به بخش جواز درملتون بفرستید. جواز امضاشده دستگاه را وارد کنید. معلومات فقط در این دستگاه می‌ماند و به وب همگام نمی‌شود.',
              'د نصب کوډ د درملتون جواز څانګې ته واستوئ. لاسلیک شوی جواز دلته ولیکئ. معلومات یوازې په دې وسیله پاتې کېږي او وېب ته نه همغږي کېږي.',
            ),
          ),
          if (device != null)
            Row(
              children: [
                Expanded(child: SelectableText(device!)),
                IconButton(
                  tooltip: t(
                    'Copy installation code',
                    'کاپی کد نصب',
                    'د نصب کوډ کاپي',
                  ),
                  onPressed: () =>
                      Clipboard.setData(ClipboardData(text: device!)),
                  icon: const Icon(Icons.copy),
                ),
              ],
            ),
          const SizedBox(height: 12),
          TextField(
            controller: token,
            autocorrect: false,
            enableSuggestions: false,
            minLines: 3,
            maxLines: 6,
            decoration: InputDecoration(
              labelText: t(
                'Signed offline license',
                'جواز امضاشده آفلاین',
                'لاسلیک شوی افلاین جواز',
              ),
            ),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: password,
            obscureText: true,
            autocorrect: false,
            enableSuggestions: false,
            decoration: InputDecoration(
              labelText: t(
                'Local owner password (10+ characters)',
                'رمز محلی مالک (حداقل ۱۰ حرف)',
                'د ځايي مالک پټنوم (لږ تر لږه ۱۰ توري)',
              ),
            ),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: confirm,
            obscureText: true,
            autocorrect: false,
            enableSuggestions: false,
            decoration: InputDecoration(
              labelText: t('Confirm password', 'تایید رمز', 'پټنوم تایید کړئ'),
            ),
          ),
          if (error != null)
            Text(
              error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
          const SizedBox(height: 16),
          FilledButton(
            onPressed: busy || device == null ? null : _activate,
            child: Text(
              t('Activate offline', 'فعال‌سازی آفلاین', 'افلاین فعالول'),
            ),
          ),
        ],
      ),
    ),
  );
}
