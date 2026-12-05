import 'package:businessos_pharmacy/core/auth/connected_credentials.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_client.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/device/device_identity_service.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/registration/presentation/mobile_registration_card.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// A session refresh must not unmount the authenticated app. Unlock identity
/// excludes expiring access tokens but includes tenant, activation and user.
class ConnectedLoginGate extends ConsumerStatefulWidget {
  const ConnectedLoginGate({
    required this.user,
    required this.localeNotifier,
    required this.child,
    super.key,
  });
  final MobileRegistration? user;
  final ValueNotifier<AppLocale> localeNotifier;
  final Widget child;
  @override
  ConsumerState<ConnectedLoginGate> createState() => _ConnectedLoginGateState();
}

class _ConnectedLoginGateState extends ConsumerState<ConnectedLoginGate> {
  final email = TextEditingController(),
      password = TextEditingController(),
      license = TextEditingController();
  String? unlocked, error;
  bool busy = false, needsLicense = false, checked = false;
  String? checkedIdentity;
  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  @override
  void initState() {
    super.initState();
    _prepare();
  }

  @override
  void didUpdateWidget(covariant ConnectedLoginGate old) {
    super.didUpdateWidget(old);
    final next = widget.user, prev = old.user;
    if (next == null && prev != null) {
      unlocked = null;
      checked = false;
      checkedIdentity = null;
    }
    if (next != null &&
        (prev == null ||
            ConnectedCredentials.identity(next) !=
                ConnectedCredentials.identity(prev))) {
      _prepare();
    }
  }

  Future<void> _prepare() async {
    final user = widget.user;
    if (user == null) return;
    final identity = ConnectedCredentials.identity(user);
    email.text = user.userEmail;
    checked = false;
    checkedIdentity = identity;
    try {
      final enrolled = await ref
          .read(connectedCredentialsProvider)
          .enrolled(user);
      if (mounted && checkedIdentity == identity) {
        setState(() {
          needsLicense = !enrolled;
          checked = true;
        });
      }
    } catch (_) {
      if (mounted && checkedIdentity == identity) {
        setState(() {
          needsLicense = true;
          checked = true;
        });
      }
    }
  }

  @override
  void dispose() {
    email.dispose();
    password.dispose();
    license.dispose();
    super.dispose();
  }

  Future<void> _login() async {
    final user = widget.user;
    if (user == null || busy || !checked) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      final credentials = ref.read(connectedCredentialsProvider);
      final repository = ref.read(mobileRegistrationRepositoryProvider);
      final identity = ConnectedCredentials.identity(user);
      if (needsLicense) {
        if (license.text.trim().isEmpty ||
            email.text.trim().isEmpty ||
            password.text.isEmpty) {
          throw const FormatException(
            'Enter the pharmacy license key, email and password.',
          );
        }
        final device = await ref.read(deviceIdentityServiceProvider).load();
        final client = MobileRegistrationClient();
        try {
          final fresh = await client.register(
            endpoint: ServerEndpoint.fromInput(
              'https://darmaltoon.com',
              ServerEndpointKind.cloud,
            ),
            device: device,
            licenseKey: license.text,
            email: email.text,
            password: password.text,
          );
          if (ConnectedCredentials.identity(fresh) != identity &&
              !(user.deviceId == null &&
                  fresh.tenantId == user.tenantId &&
                  fresh.activationId == user.activationId &&
                  fresh.userId == user.userId)) {
            throw StateError(
              'Sign in using the original pharmacy and user. Existing records have not been changed.',
            );
          }
          final current = await repository.load();
          if (current == null ||
              ConnectedCredentials.identity(current) != identity) {
            throw StateError('Registration changed.');
          }
          await credentials.enrollAfterServerAuth(fresh, password.text);
          await repository.save(fresh);
          if (!mounted) return;
          setState(() => unlocked = ConnectedCredentials.identity(fresh));
          ref.invalidate(mobileRegistrationProvider);
        } finally {
          client.close();
        }
      } else {
        if (!await credentials.unlock(user, email.text, password.text)) {
          throw StateError(
            'Incorrect email/password or temporary retry delay.',
          );
        }
        final current = await repository.load();
        if (current == null ||
            ConnectedCredentials.identity(current) != identity) {
          throw StateError('Registration changed.');
        }
        if (mounted) setState(() => unlocked = identity);
      }
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    } finally {
      if (mounted) {
        setState(() {
          busy = false;
          password.clear();
          license.clear();
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = widget.user;
    if (user != null && unlocked == ConnectedCredentials.identity(user)) {
      return widget.child;
    }
    return Scaffold(
      appBar: AppBar(
        title: const Text('Darmaltoon'),
        actions: [
          PopupMenuButton<AppLocale>(
            icon: const Icon(Icons.language),
            onSelected: (v) => widget.localeNotifier.value = v,
            itemBuilder: (_) => [
              for (final v in AppLocale.values)
                PopupMenuItem(value: v, child: Text(v.label)),
            ],
          ),
        ],
      ),
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(24),
          children: [
            const Center(child: DarmaltoonBrandMark()),
            const SizedBox(height: 20),
            if (user == null)
              MobileRegistrationCard(
                onAuthenticated: (registration) {
                  if (mounted) {
                    setState(
                      () => unlocked = ConnectedCredentials.identity(
                        registration,
                      ),
                    );
                  }
                },
              )
            else ...[
              Text(
                user.tenantName,
                style: Theme.of(context).textTheme.headlineSmall,
              ),
              Text(
                t(
                  'Sign in to your pharmacy',
                  'ورود به دواخانه',
                  'خپل درملتون ته ننوزئ',
                ),
              ),
              const SizedBox(height: 16),
              if (!checked)
                const LinearProgressIndicator()
              else ...[
                if (needsLicense) ...[
                  Text(
                    t(
                      'One-time sign-in verification for this existing installation. Your saved stock and sales will remain intact.',
                      'تایید یک‌باره ورود برای این نصب؛ موجودی و فروش محفوظ می‌ماند.',
                      'د دې نصب لپاره یو ځل د ننوتلو تایید؛ زېرمه او پلور خوندي پاتې کېږي.',
                    ),
                  ),
                  TextField(
                    controller: license,
                    autocorrect: false,
                    enableSuggestions: false,
                    decoration: InputDecoration(
                      labelText: t('License key', 'کلید جواز', 'د جواز کیلي'),
                    ),
                  ),
                ],
                const SizedBox(height: 12),
                TextField(
                  controller: email,
                  keyboardType: TextInputType.emailAddress,
                  autocorrect: false,
                  decoration: InputDecoration(
                    labelText: t(
                      'Email / username',
                      'ایمیل / نام کاربری',
                      'برېښنالیک / کارن نوم',
                    ),
                  ),
                ),
                const SizedBox(height: 12),
                TextField(
                  controller: password,
                  obscureText: true,
                  autocorrect: false,
                  enableSuggestions: false,
                  onSubmitted: (_) => _login(),
                  decoration: InputDecoration(
                    labelText: t('Password', 'رمز عبور', 'پټنوم'),
                  ),
                ),
                if (error != null)
                  Text(
                    error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                const SizedBox(height: 16),
                FilledButton(
                  onPressed: busy ? null : _login,
                  child: Text(t('Sign in', 'ورود', 'ننوتل')),
                ),
                if (!needsLicense)
                  TextButton(
                    onPressed: busy
                        ? null
                        : () => setState(() => needsLicense = true),
                    child: Text(
                      t(
                        'Verify changed password online',
                        'تایید رمز جدید آنلاین',
                        'نوی پټنوم آنلاین تایید کړئ',
                      ),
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
