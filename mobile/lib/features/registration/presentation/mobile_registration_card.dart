import 'package:businessos_pharmacy/core/auth/connected_credentials.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_client.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/device/device_identity.dart';
import 'package:businessos_pharmacy/core/device/device_identity_service.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/network/connection_profile.dart';
import 'package:businessos_pharmacy/core/network/connection_profile_repository.dart';
import 'package:businessos_pharmacy/core/network/deployment_mode.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_activation_page.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class MobileRegistrationCard extends ConsumerStatefulWidget {
  const MobileRegistrationCard({this.onAuthenticated, super.key});
  final void Function(MobileRegistration)? onAuthenticated;

  @override
  ConsumerState<MobileRegistrationCard> createState() =>
      _MobileRegistrationCardState();
}

class _MobileRegistrationCardState
    extends ConsumerState<MobileRegistrationCard> {
  final TextEditingController _pharmacyCodeController = TextEditingController();
  final TextEditingController _licenseController = TextEditingController();
  final TextEditingController _emailController = TextEditingController();
  final TextEditingController _passwordController = TextEditingController();

  bool _registering = false;
  bool _credentialsStep = false;
  bool _trialMode = false;
  String? _error;

  @override
  void dispose() {
    _pharmacyCodeController.dispose();
    _licenseController.dispose();
    _emailController.dispose();
    _passwordController.dispose();
    super.dispose();
  }

  Future<void> _register() async {
    final AppStrings strings = AppStrings.of(context);

    setState(() {
      _registering = true;
      _error = null;
    });

    try {
      final SecureStore store = ref.read(secureStoreProvider);
      final ConnectionProfileRepository profileRepository =
          ConnectionProfileRepository(
            store,
            defaultCloudUri: AppEnvironment.current.apiBaseUri,
          );
      final ConnectionProfile profile = await profileRepository.load();
      final List<ServerEndpoint> candidates = _candidates(profile);

      if (candidates.isEmpty) {
        throw MobileRegistrationException(strings.noServerConfigured);
      }

      final DeviceIdentity device = await ref
          .read(deviceIdentityServiceProvider)
          .load();
      final MobileRegistrationClient client = MobileRegistrationClient();

      MobileRegistration? registration;
      MobileRegistrationException? lastError;

      try {
        for (final ServerEndpoint endpoint in candidates) {
          try {
            registration = await client.register(
              endpoint: endpoint,
              device: device,
              licenseKey: _licenseController.text,
              email: _emailController.text,
              password: _passwordController.text,
            );
            break;
          } on MobileRegistrationException catch (error) {
            lastError = error;
            if (!error.retryable || profile.mode != DeploymentMode.automatic) {
              rethrow;
            }
          }
        }
      } finally {
        client.close();
      }

      if (registration == null) {
        throw lastError ??
            MobileRegistrationException(strings.noServerConfigured);
      }

      await _persistRegistration(
        registration,
        profileRepository: profileRepository,
        profile: profile,
      );

      _licenseController.clear();
      _passwordController.clear();

      if (!mounted) {
        return;
      }

      setState(() {
        _registering = false;
      });
    } on MobileRegistrationException catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _registering = false;
        _error = error.message;
      });
    } on FormatException catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _registering = false;
        _error = error.message.toString();
      });
    } on Object {
      if (!mounted) {
        return;
      }
      setState(() {
        _registering = false;
        _error = 'Unable to save registration. Please try again.';
      });
    }
  }

  Future<void> _startTrial() async {
    setState(() {
      _registering = true;
      _error = null;
    });

    try {
      final SecureStore store = ref.read(secureStoreProvider);
      final ConnectionProfileRepository profileRepository =
          ConnectionProfileRepository(
            store,
            defaultCloudUri: AppEnvironment.current.apiBaseUri,
          );
      final ConnectionProfile profile = await profileRepository.load();
      final Uri? apiBaseUri = AppEnvironment.current.apiBaseUri;
      if (apiBaseUri == null) {
        throw const MobileRegistrationException(
          'The BusinessOS licensing server is not configured.',
        );
      }
      final ServerEndpoint licensingEndpoint = ServerEndpoint.fromUri(
        apiBaseUri,
        ServerEndpointKind.cloud,
      );
      final DeviceIdentity device = await ref
          .read(deviceIdentityServiceProvider)
          .load();

      final MobileRegistrationClient client = MobileRegistrationClient();
      late final MobileRegistration registration;
      try {
        registration = await client.startTrial(
          endpoint: licensingEndpoint,
          device: device,
          pharmacyCode: _pharmacyCodeController.text,
          email: _emailController.text,
          password: _passwordController.text,
        );
      } finally {
        client.close();
      }

      await _persistRegistration(
        registration,
        profileRepository: profileRepository,
        profile: profile,
      );

      _pharmacyCodeController.clear();
      _licenseController.clear();
      _passwordController.clear();

      if (!mounted) {
        return;
      }

      setState(() {
        _registering = false;
      });
    } on MobileRegistrationException catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _registering = false;
        _error = error.message;
      });
    } on FormatException catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _registering = false;
        _error = error.message.toString();
      });
    } on Object {
      if (!mounted) {
        return;
      }
      setState(() {
        _registering = false;
        _error = 'Unable to save registration. Please try again.';
      });
    }
  }

  Future<void> _persistRegistration(
    MobileRegistration registration, {
    required ConnectionProfileRepository profileRepository,
    required ConnectionProfile profile,
  }) async {
    // Validate the supplied endpoint before persisting credentials, so a
    // malformed server response cannot leave a partially activated device.
    final String? cloudBaseUrl = registration.cloudBaseUrl;
    if (cloudBaseUrl != null && cloudBaseUrl.isNotEmpty) {
      final ServerEndpoint cloud = const RegisteredServerPolicy().cloud(
        registration,
      )!;
      await profileRepository.save(
        ConnectionProfile(
          mode: profile.mode,
          localEndpoint: profile.localEndpoint,
          cloudEndpoint: cloud,
        ),
      );
    }

    await ref
        .read(connectedCredentialsProvider)
        .enrollAfterServerAuth(registration, _passwordController.text);
    await ref.read(mobileRegistrationRepositoryProvider).save(registration);
    widget.onAuthenticated?.call(registration);

    ref.invalidate(mobileRegistrationProvider);
  }

  Future<void> _unregister() async {
    if (_registering) return;
    if (MobileSyncEngine.isRunning) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Finish synchronization before unregistering.'),
        ),
      );
      return;
    }
    setState(() => _registering = true);
    try {
      final current = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      final db = await ref.read(pharmacyDatabaseProvider.future);
      final status = await MobileSyncRepository(db).status();
      if (!mounted) return;
      if (status.pending > 0 || status.rejected > 0) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              medicineText(
                context,
                'Resolve pending and rejected transactions before unregistering.',
                'قبل از لغو ثبت، معاملات معلق و ردشده را حل کنید.',
                'له ثبت لغوه کولو مخکې پاتې او رد شوې راکړې ورکړې حل کړئ.',
              ),
            ),
          ),
        );
        return;
      }
      final approved = await showDialog<bool>(
        context: context,
        builder: (dialog) => AlertDialog(
          title: Text(AppStrings.of(dialog).unregisterDevice),
          content: Text(
            medicineText(
              dialog,
              'Unregister this device? You will need valid credentials to reconnect. Local records are not deleted.',
              'ثبت دستگاه لغو شود؟ برای اتصال دوباره به معلومات معتبر نیاز دارید. سوابق محلی حذف نمی‌شوند.',
              'د وسیلې ثبت لغوه شي؟ د بیا نښلولو لپاره معتبر معلومات اړین دي. ځايي سوابق نه حذف کېږي.',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialog, false),
              child: Text(MaterialLocalizations.of(dialog).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialog, true),
              child: Text(AppStrings.of(dialog).unregisterDevice),
            ),
          ],
        ),
      );
      if (!mounted || approved != true) return;
      final latest = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      final finalStatus = await MobileSyncRepository(db).status();
      if (!mounted) return;
      if (current == null ||
          latest == null ||
          latest.tenantId != current.tenantId ||
          latest.userId != current.userId ||
          MobileSyncEngine.isRunning ||
          finalStatus.pending > 0 ||
          finalStatus.rejected > 0) {
        throw StateError(
          'Registration or pending transactions changed. Refresh and retry.',
        );
      }
      await ref.read(mobileRegistrationRepositoryProvider).clear();
      ref.invalidate(mobileRegistrationProvider);
      ref.invalidate(localDatabaseScopeProvider);
      ref.invalidate(pharmacyDatabaseProvider);
      if (mounted) setState(() => _error = null);
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(error.toString())));
      }
    } finally {
      if (mounted) setState(() => _registering = false);
    }
  }

  List<ServerEndpoint> _candidates(ConnectionProfile profile) {
    final cloud = profile.cloudEndpoint;
    final local = profile.localEndpoint;
    final trustedCloud =
        cloud != null && RegisteredServerPolicy.trustedOrigin(cloud.uri)
        ? cloud
        : null;
    final trustedLocal =
        local != null &&
            RegisteredServerPolicy.trustedOrigin(local.uri) &&
            (trustedCloud == null ||
                RegisteredServerPolicy.sameOrigin(local.uri, trustedCloud.uri))
        ? local
        : null;
    return switch (profile.mode) {
      DeploymentMode.local => [?trustedLocal],
      DeploymentMode.cloud => [?trustedCloud],
      DeploymentMode.automatic => [
        ?trustedLocal,
        if (trustedCloud != null &&
            (trustedLocal == null ||
                !RegisteredServerPolicy.sameOrigin(
                  trustedLocal.uri,
                  trustedCloud.uri,
                )))
          trustedCloud,
      ],
    };
  }

  @override
  Widget build(BuildContext context) {
    final AppStrings strings = AppStrings.of(context);
    final AsyncValue<MobileRegistration?> registration = ref.watch(
      mobileRegistrationProvider,
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: registration.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (Object error, StackTrace stackTrace) =>
              Text(error.toString()),
          data: (MobileRegistration? current) {
            if (current != null) {
              return Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: <Widget>[
                  Text(
                    strings.registeredDevice,
                    style: Theme.of(context).textTheme.titleMedium
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                  const SizedBox(height: 8),
                  Text(current.tenantName),
                  Text('${current.userName} • ${current.userEmail}'),
                  const SizedBox(height: 8),
                  Text(
                    'Access expires: ${current.accessExpiresAt.toLocal()}',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  Text(
                    'Offline lease expires: ${current.leaseExpiresAt.toLocal()}',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  if (current.accessExpired ||
                      current.leaseExpired) ...<Widget>[
                    const SizedBox(height: 8),
                    Text(
                      current.leaseExpired
                          ? 'Offline transactions are unavailable until the lease is renewed. Connect to the pharmacy server and synchronize.'
                          : 'The online session has expired. Connect to the pharmacy server and synchronize to renew it.',
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                      ),
                    ),
                  ],
                  const SizedBox(height: 16),
                  OutlinedButton.icon(
                    onPressed: _registering ? null : _unregister,
                    icon: const Icon(Icons.swap_horiz_rounded),
                    label: Text(strings.unregisterDevice),
                  ),
                ],
              );
            }

            return Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Text(
                  strings.registrationTitle,
                  style: Theme.of(context).textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.w800),
                ),
                const SizedBox(height: 8),
                OutlinedButton.icon(
                  onPressed: _registering
                      ? null
                      : () => Navigator.of(context).push(
                          MaterialPageRoute<void>(
                            builder: (_) => const StandaloneActivationPage(),
                          ),
                        ),
                  icon: const Icon(Icons.phonelink_lock),
                  label: Text(
                    medicineText(
                      context,
                      'Activate standalone offline pharmacy',
                      'فعال‌سازی دواخانه مستقل آفلاین',
                      'خپلواک افلاین درملتون فعال کړئ',
                    ),
                  ),
                ),
                if (!_credentialsStep) ...[
                  Text(
                    medicineText(
                      context,
                      'Step 1 — Activate your pharmacy',
                      'مرحله ۱ — فعال‌سازی دواخانه',
                      'لومړی ګام — درملتون فعال کړئ',
                    ),
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: _licenseController,
                    autocorrect: false,
                    enableSuggestions: false,
                    decoration: InputDecoration(labelText: strings.licenseKey),
                  ),
                  const SizedBox(height: 12),
                  FilledButton(
                    onPressed: _registering
                        ? null
                        : () {
                            if (_licenseController.text.trim().isEmpty) {
                              setState(
                                () =>
                                    _error = 'Enter your pharmacy license key.',
                              );
                              return;
                            }
                            setState(() {
                              _credentialsStep = true;
                              _trialMode = false;
                              _error = null;
                            });
                          },
                    child: Text(
                      medicineText(
                        context,
                        'Continue to sign in',
                        'ادامه ورود',
                        'ننوتلو ته دوام ورکړئ',
                      ),
                    ),
                  ),
                  const SizedBox(height: 16),
                  TextField(
                    controller: _pharmacyCodeController,
                    autocorrect: false,
                    enableSuggestions: false,
                    decoration: InputDecoration(
                      labelText: medicineText(
                        context,
                        'Pharmacy code (trial)',
                        'کد دواخانه (آزمایشی)',
                        'د درملتون کوډ (ازمایښتي)',
                      ),
                    ),
                  ),
                  OutlinedButton(
                    onPressed: _registering
                        ? null
                        : () {
                            if (_pharmacyCodeController.text.trim().isEmpty) {
                              setState(
                                () => _error =
                                    'Enter the provisioned pharmacy code.',
                              );
                              return;
                            }
                            setState(() {
                              _credentialsStep = true;
                              _trialMode = true;
                              _error = null;
                            });
                          },
                    child: Text(
                      medicineText(
                        context,
                        'Continue with trial',
                        'ادامه آزمایشی',
                        'ازمایښتي دوام ورکړئ',
                      ),
                    ),
                  ),
                ] else ...[
                  Text(
                    medicineText(
                      context,
                      'Step 2 — Sign in',
                      'مرحله ۲ — ورود',
                      'دویم ګام — ننوتل',
                    ),
                  ),
                  TextField(
                    controller: _emailController,
                    keyboardType: TextInputType.emailAddress,
                    autocorrect: false,
                    decoration: InputDecoration(labelText: strings.email),
                  ),
                  const SizedBox(height: 12),
                  TextField(
                    controller: _passwordController,
                    obscureText: true,
                    autocorrect: false,
                    enableSuggestions: false,
                    decoration: InputDecoration(labelText: strings.password),
                    onSubmitted: (_) {
                      if (!_registering) {
                        if (_trialMode) {
                          _startTrial();
                        } else {
                          _register();
                        }
                      }
                    },
                  ),
                  TextButton(
                    onPressed: _registering
                        ? null
                        : () => setState(() {
                            _credentialsStep = false;
                            _error = null;
                            _passwordController.clear();
                          }),
                    child: Text(
                      medicineText(
                        context,
                        'Back to activation',
                        'بازگشت به فعال‌سازی',
                        'فعالولو ته بېرته',
                      ),
                    ),
                  ),
                ],
                if (_error != null) ...<Widget>[
                  const SizedBox(height: 12),
                  Text(
                    _error!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                ],
                const SizedBox(height: 16),
                if (_credentialsStep)
                  FilledButton.icon(
                    onPressed: _registering
                        ? null
                        : (_trialMode ? _startTrial : _register),
                    icon: const Icon(Icons.verified_user_outlined),
                    label: Text(
                      _registering
                          ? strings.registering
                          : medicineText(context, "Sign in", "ورود", "ننوتل"),
                    ),
                  ),
              ],
            );
          },
        ),
      ),
    );
  }
}
