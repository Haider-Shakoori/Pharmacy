import 'package:businessos_pharmacy/core/auth/connected_activation.dart';
import 'package:businessos_pharmacy/core/auth/connected_credentials.dart';
import 'package:businessos_pharmacy/core/auth/connected_reauthentication.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/online/presentation/online_pos_workspace.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_activation_page.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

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
  ConnectedActivation? activation;
  String? unlocked, error;
  bool busy = false, checked = false, online = false, releasedRequired = false;
  int generation = 0;
  bool unlockedOnlineOnly = false;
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
      activation = null;
      _prepare();
    }
    if (next != null &&
        (prev == null ||
            ConnectedCredentials.identity(next) !=
                ConnectedCredentials.identity(prev))) {
      _prepare();
    }
  }

  Future<void> _prepare() async {
    final attempt = ++generation;
    final user = widget.user;
    checked = false;
    if (user != null) email.text = user.userEmail;
    try {
      final pending = user == null
          ? await ref.read(connectedActivationRepositoryProvider).load()
          : null;
      final released =
          user?.releasedProtocol == true ||
          await ReleasedMobileProtocol(store: ref.read(secureStoreProvider))
              .requiredForInstallation();
      final onlineOnly =
          user != null &&
          await ReleasedMobileProtocol(store: ref.read(secureStoreProvider))
              .isOnlineOnlyCredential(user);
      final mustOnline =
          user == null ||
          onlineOnly ||
          (released && !user.releasedProtocol) ||
          !await ref.read(connectedCredentialsProvider).enrolled(user);
      if (mounted && attempt == generation) {
        setState(() {
          activation = pending;
          releasedRequired = released;
          online = mustOnline;
          checked = true;
          error = null;
        });
      }
    } catch (failure) {
      reportAppFailure(FailureArea.authentication, failure);
      if (mounted && attempt == generation) {
        setState(() {
          online = true;
          releasedRequired = true;
          checked = true;
          error = t(
            'Unable to read saved activation. Retry.',
            'خواندن فعال‌سازی ممکن نیست. دوباره تلاش کنید.',
            'فعالول ونه لوستل شول. بیا هڅه وکړئ.',
          );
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

  Future<void> _activate() async {
    if (busy || !checked || widget.user != null || activation != null) return;
    setState(() {
      busy = true;
      error = null;
    });
    try {
      if (license.text.trim().isEmpty) {
        throw const FormatException('Enter your pharmacy license key.');
      }
      final pending = await ref.read(activateConnectedDeviceProvider)(
        license.text,
      );
      if (mounted) {
        setState(() {
          activation = pending;
          online = true;
          license.clear();
        });
      }
    } catch (e) {
      reportAppFailure(FailureArea.authentication, e);
      if (mounted) {
        setState(() => error = failureMessage(context, classifyFailure(e)));
      }
    } finally {
      if (mounted) setState(() => busy = false);
    }
  }

  Future<void> _login() async {
    final user = widget.user;
    if (busy ||
        !checked ||
        (user == null && activation == null && !releasedRequired)) {
      return;
    }
    setState(() {
      busy = true;
      error = null;
    });
    try {
      if (email.text.trim().isEmpty || password.text.isEmpty) {
        throw const FormatException('Enter your email and password.');
      }
      if (online || user == null) {
        final MobileRegistration fresh;
        if (releasedRequired) {
          if (license.text.trim().isEmpty) {
            throw const FormatException('Enter your pharmacy license key.');
          }
          fresh = await ref.read(releasedConnectedSignInProvider)(
            previous: user,
            activation: activation,
            license: license.text,
            email: email.text,
            password: password.text,
          );
          license.clear();
        } else {
          fresh = await ref.read(connectedOnlineSignInProvider)(
            previous: user,
            activation: activation,
            email: email.text,
            password: password.text,
          );
        }
        if (!mounted) return;
        final mode = await ReleasedMobileProtocol(
          store: ref.read(secureStoreProvider),
        ).isOnlineOnlyCredential(fresh);
        if (!mounted) return;
        setState(() {
          unlockedOnlineOnly = mode;
          unlocked = ConnectedCredentials.identity(fresh);
        });
        ref.invalidate(mobileRegistrationProvider);
      } else {
        final creds = ref.read(connectedCredentialsProvider);
        if (!await creds.unlock(user, email.text, password.text)) {
          throw const FormatException(
            'Incorrect email/password or temporary retry delay.',
          );
        }
        final current = await ref
            .read(mobileRegistrationRepositoryProvider)
            .load();
        if (current == null ||
            ConnectedCredentials.identity(current) !=
                ConnectedCredentials.identity(user)) {
          throw const FormatException(
            'Registration changed. Please sign in again.',
          );
        }
        if (current.releasedProtocol) {
          // A saved password alone does not select an operational workspace.
          await ReleasedMobileProtocol(store: ref.read(secureStoreProvider))
              .verifyRegistration(current, requireOffline: true);
        }
        if (mounted) {
          setState(() {
            unlockedOnlineOnly = false;
            unlocked = ConnectedCredentials.identity(user);
          });
        }
      }
    } catch (e) {
      reportAppFailure(FailureArea.authentication, e);
      if (mounted) {
        setState(() => error = failureMessage(context, classifyFailure(e)));
      }
    } finally {
      if (mounted) {
        setState(() {
          busy = false;
          password.clear();
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final user = widget.user;
    if (user != null && unlocked == ConnectedCredentials.identity(user)) {
      if (unlockedOnlineOnly) {
        return OnlinePosWorkspace(
          key: ValueKey(unlocked),
          registration: user,
          onLock: () {
            setState(() {
              unlocked = null;
              online = true;
              password.clear();
            });
          },
        );
      }
      return widget.child;
    }
    final activated = user != null || activation != null || releasedRequired;
    return Scaffold(
      appBar: AppBar(
        title: const Text('Darmaltoon'),
        actions: [
          IconButton(
            tooltip: failureText(
              context,
              'Diagnostics',
              'عیب‌یابی',
              'ستونزې موندنه',
            ),
            onPressed: () => Navigator.of(context).push<void>(
              MaterialPageRoute(builder: (_) => const AppDiagnosticsView()),
            ),
            icon: const Icon(Icons.bug_report_outlined),
          ),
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
            const SizedBox(height: 24),
            if (!checked)
              const LinearProgressIndicator()
            else if (!activated) ...[
              Text(
                t(
                  'Activate your pharmacy',
                  'فعال‌سازی دواخانه',
                  'خپل درملتون فعال کړئ',
                ),
                style: Theme.of(context).textTheme.headlineSmall,
              ),
              const SizedBox(height: 8),
              Text(
                t(
                  'Enter your license key once to activate this device.',
                  'کلید جواز را یک بار برای فعال‌سازی دستگاه وارد کنید.',
                  'د وسیلې فعالولو لپاره د جواز کیلي یو ځل ولیکئ.',
                ),
              ),
              const SizedBox(height: 20),
              TextField(
                key: const ValueKey('activation-license'),
                controller: license,
                autocorrect: false,
                enableSuggestions: false,
                onSubmitted: (_) => _activate(),
                decoration: InputDecoration(
                  labelText: t('License key', 'کلید جواز', 'د جواز کیلي'),
                ),
              ),
              if (error != null)
                Text(
                  error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              const SizedBox(height: 16),
              FilledButton(
                key: const ValueKey('activate-device'),
                onPressed: busy ? null : _activate,
                child: Text(t('Activate', 'فعال‌سازی', 'فعالول')),
              ),
              TextButton(
                onPressed: busy
                    ? null
                    : () => launchUrl(
                        Uri.parse('https://darmaltoon.com'),
                        mode: LaunchMode.externalApplication,
                      ),
                child: Text(
                  t(
                    'Not registered? Visit Darmaltoon',
                    'ثبت‌نام نکرده‌اید؟ به درملتون مراجعه کنید',
                    'ثبت نه یاست؟ درملتون ته لاړ شئ',
                  ),
                ),
              ),
              TextButton(
                onPressed: busy
                    ? null
                    : () => Navigator.of(context).push(
                        MaterialPageRoute<void>(
                          builder: (_) => const StandaloneActivationPage(),
                        ),
                      ),
                child: Text(
                  t(
                    'Standalone offline license',
                    'جواز مستقل آفلاین',
                    'خپلواک افلاین جواز',
                  ),
                ),
              ),
            ] else ...[
              Text(
                user?.tenantName ?? activation?.tenantName ?? 'Darmaltoon',
                style: Theme.of(context).textTheme.headlineSmall,
              ),
              Text(
                t(
                  'Sign in to your pharmacy',
                  'ورود به دواخانه',
                  'خپل درملتون ته ننوزئ',
                ),
              ),
              const SizedBox(height: 20),
              if (releasedRequired && online) ...[
                TextField(
                  key: const ValueKey('released-license'),
                  controller: license,
                  autocorrect: false,
                  obscureText: true,
                  decoration: InputDecoration(
                    labelText: t('License key', 'کلید جواز', 'د جواز کیلي'),
                  ),
                ),
                const SizedBox(height: 12),
              ],
              TextField(
                key: const ValueKey('login-email'),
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
                key: const ValueKey('login-password'),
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
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              const SizedBox(height: 16),
              FilledButton(
                key: const ValueKey('login-submit'),
                onPressed: busy ? null : _login,
                child: Text(t('Sign in', 'ورود', 'ننوتل')),
              ),
              if (user != null && !online)
                TextButton(
                  onPressed: busy
                      ? null
                      : () => setState(() {
                          online = true;
                          error = null;
                        }),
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
        ),
      ),
    );
  }
}
