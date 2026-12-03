import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('supported locales map to the intended Flutter direction', () {
    expect(AppLocale.english.locale.languageCode, 'en');
    expect(AppLocale.dari.locale.languageCode, 'fa');
    expect(AppLocale.pashto.locale.languageCode, 'ps');
    expect(AppLocale.english.isRtl, isFalse);
    expect(AppLocale.dari.isRtl, isTrue);
    expect(AppLocale.pashto.isRtl, isTrue);
  });

  test('unknown language codes fail safe to English', () {
    expect(AppLocale.fromCode('unknown'), AppLocale.english);
    expect(AppLocale.fromCode(null), AppLocale.english);
  });
}
