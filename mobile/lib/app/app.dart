import 'package:businessos_pharmacy/app/router.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_verification_worker.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/localization/locale_preferences.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class BusinessOsPharmacyApp extends ConsumerStatefulWidget {
  const BusinessOsPharmacyApp({super.key});

  @override
  ConsumerState<BusinessOsPharmacyApp> createState() =>
      _BusinessOsPharmacyAppState();
}

class _BusinessOsPharmacyAppState extends ConsumerState<BusinessOsPharmacyApp>
    with WidgetsBindingObserver {
  late final ReleasedMobileVerificationWorker _verification;
  late final ValueNotifier<AppLocale> _localeNotifier;
  late final RouterConfig<Object> _router;
  late final LocalePreferences _preferences;
  bool _restoring = false;
  bool _selected = false;
  Future<void> _writes = Future<void>.value();

  @override
  void initState() {
    super.initState();
    _localeNotifier = ValueNotifier<AppLocale>(AppLocale.english);
    _router = createAppRouter(_localeNotifier);
    _preferences = LocalePreferences(ref.read(secureStoreProvider));
    _localeNotifier.addListener(_persistLocale);
    _restoreLocale();
    WidgetsBinding.instance.addObserver(this);
    _verification = ReleasedMobileVerificationWorker(
      ref.read(mobileRegistrationRepositoryProvider),
      ref.read(secureStoreProvider),
      () {
        if (mounted) ref.invalidate(mobileRegistrationProvider);
      },
    );
    _verification.resume();
  }

  Future<void> _restoreLocale() async {
    try {
      final locale = await _preferences.load();
      if (!mounted || _selected) return;
      _restoring = true;
      _localeNotifier.value = locale;
      _restoring = false;
    } catch (error) {
      reportAppFailure(FailureArea.startup, error, notify: true);
      // Device storage failure must not prevent opening the offline app.
    }
  }

  void _persistLocale() {
    if (_restoring) return;
    _selected = true;
    final locale = _localeNotifier.value;
    _writes = _writes.then((_) async {
      try {
        await _preferences.save(locale);
      } catch (error) {
        reportAppFailure(FailureArea.startup, error);
        // Language remains usable for this session if storage is unavailable.
      }
    });
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if (state == AppLifecycleState.resumed) {
      _verification.resume();
    } else {
      _verification.pause();
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _verification.dispose();
    _localeNotifier.removeListener(_persistLocale);
    _localeNotifier.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return ValueListenableBuilder<AppLocale>(
      valueListenable: _localeNotifier,
      builder: (BuildContext context, AppLocale appLocale, Widget? child) {
        return MaterialApp.router(
          debugShowCheckedModeBanner: false,
          title: 'Darmaltoon',
          theme: AppTheme.light(),
          routerConfig: _router,
          locale: appLocale.locale,
          supportedLocales: AppLocale.values
              .map((AppLocale locale) => locale.locale)
              .toList(growable: false),
          localizationsDelegates: darmaltoonLocalizationDelegates,
          builder: (context, child) => Directionality(
            textDirection: appLocale.isRtl
                ? TextDirection.rtl
                : TextDirection.ltr,
            child: AppFailureNotice(child: child ?? const SizedBox.shrink()),
          ),
        );
      },
    );
  }
}
