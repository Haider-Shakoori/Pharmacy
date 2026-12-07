import 'package:businessos_pharmacy/app/router.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_verification_worker.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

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

  @override
  void initState() {
    super.initState();
    _localeNotifier = ValueNotifier<AppLocale>(AppLocale.english);
    _router = createAppRouter(_localeNotifier);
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
          localizationsDelegates: GlobalMaterialLocalizations.delegates,
        );
      },
    );
  }
}
