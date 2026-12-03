import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('medicine registration labels exist in every supported locale', () {
    for (final AppLocale locale in AppLocale.values) {
      final ModuleStrings strings = ModuleStrings.forLocale(locale);

      expect(strings.scanOffline, isNotEmpty);
      expect(strings.camera, isNotEmpty);
      expect(strings.gallery, isNotEmpty);
      expect(strings.reviewScannedDetails, isNotEmpty);
      expect(strings.registerMedicine, isNotEmpty);
      expect(strings.approveMedicineRegistration, isNotEmpty);
      expect(strings.imagesAdded(1), isNot(contains('image(s)')));
      expect(strings.imagesAdded(2), contains('2'));
    }
  });

  test('Dari and Pashto do not fall back to English registration labels', () {
    final ModuleStrings english = ModuleStrings.forLocale(AppLocale.english);
    for (final AppLocale locale in <AppLocale>[
      AppLocale.dari,
      AppLocale.pashto,
    ]) {
      final ModuleStrings strings = ModuleStrings.forLocale(locale);
      expect(strings.reviewScannedDetails, isNot(english.reviewScannedDetails));
      expect(strings.registerMedicine, isNot(english.registerMedicine));
      expect(strings.useReviewedDetails, isNot(english.useReviewedDetails));
    }
  });

  test('purchasing labels exist and are translated for Dari and Pashto', () {
    final ModuleStrings english = ModuleStrings.forLocale(AppLocale.english);
    for (final AppLocale locale in AppLocale.values) {
      final ModuleStrings strings = ModuleStrings.forLocale(locale);
      expect(strings.purchasing, isNotEmpty);
      expect(strings.purchasingSubtitle, isNotEmpty);
      expect(strings.registerToViewPurchasing, isNotEmpty);
      expect(strings.searchSupplier, isNotEmpty);
      expect(strings.searchOrder, isNotEmpty);
      expect(strings.receiving.replaceAll('{order}', 'PO-1'), contains('PO-1'));
      expect(strings.receivingInstructions, isNotEmpty);
      expect(strings.receivedQuantity, isNotEmpty);
      expect(strings.expiryDate, isNotEmpty);
      expect(strings.queueGoodsReceipt, isNotEmpty);
    }
    expect(
      ModuleStrings.forLocale(AppLocale.dari).purchasing,
      isNot(english.purchasing),
    );
    expect(
      ModuleStrings.forLocale(AppLocale.pashto).purchasing,
      isNot(english.purchasing),
    );
    expect(
      ModuleStrings.forLocale(AppLocale.dari).queueGoodsReceipt,
      isNot(english.queueGoodsReceipt),
    );
    expect(
      ModuleStrings.forLocale(AppLocale.pashto).queueGoodsReceipt,
      isNot(english.queueGoodsReceipt),
    );
  });
}
