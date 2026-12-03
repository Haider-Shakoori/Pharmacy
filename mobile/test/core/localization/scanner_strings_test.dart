import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/scanner_strings.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('scanner labels exist in every supported locale', () {
    for (final AppLocale locale in AppLocale.values) {
      final ScannerStrings strings = ScannerStrings.forLocale(locale);
      expect(strings.scanTitle, isNotEmpty);
      expect(strings.enterCodeTitle, isNotEmpty);
      expect(strings.barcodeOrQrValue, isNotEmpty);
      expect(strings.alignBarcode, isNotEmpty);
      expect(strings.cameraUnavailable('test'), contains('test'));
    }
  });

  test('Dari and Pashto scanner titles are translated', () {
    final ScannerStrings english = ScannerStrings.forLocale(AppLocale.english);
    expect(
      ScannerStrings.forLocale(AppLocale.dari).scanTitle,
      isNot(english.scanTitle),
    );
    expect(
      ScannerStrings.forLocale(AppLocale.pashto).scanTitle,
      isNot(english.scanTitle),
    );
  });
}
