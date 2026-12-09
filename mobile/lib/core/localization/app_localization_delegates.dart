import 'package:flutter/cupertino.dart';
import 'package:flutter_localizations/flutter_localizations.dart';

/// Flutter supplies Material and Widgets Pashto translations, but no Cupertino
/// bundle in the pinned SDK. Only missing native Cupertino strings use Dari;
/// app-specific strings still resolve from the selected Pashto locale.
class _PashtoCupertinoFallback
    extends LocalizationsDelegate<CupertinoLocalizations> {
  const _PashtoCupertinoFallback();

  @override
  bool isSupported(Locale locale) => locale.languageCode == 'ps';

  @override
  Future<CupertinoLocalizations> load(Locale locale) =>
      GlobalCupertinoLocalizations.delegate.load(
        GlobalCupertinoLocalizations.delegate.isSupported(locale)
            ? locale
            : const Locale('fa'),
      );

  @override
  bool shouldReload(_PashtoCupertinoFallback old) => false;
}

const darmaltoonLocalizationDelegates = <LocalizationsDelegate<dynamic>>[
  _PashtoCupertinoFallback(),
  ...GlobalMaterialLocalizations.delegates,
];
