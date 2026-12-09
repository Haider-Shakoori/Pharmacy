import 'package:businessos_pharmacy/features/medicines/domain/medicine_image_acquisition.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_coordinator.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_review.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_scan_flow.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

class _LocalImages implements LocalMedicineImageSource {
  @override
  Future<String?> captureImage() async => '/tmp/medicine.jpg';

  @override
  Future<String?> chooseLocalImage() async => '/tmp/medicine.jpg';
}

class _OfflineOcr implements NativeMedicineOcr {
  @override
  Future<bool> get isAvailable async => true;

  @override
  Future<List<String>> recognizeLocalImage(String imagePath) async => [
    'Paracetamol 500mg tablets',
  ];
}

class _MultiOcr implements NativeMedicineOcr {
  int calls = 0;
  @override
  Future<bool> get isAvailable async => true;
  @override
  Future<List<String>> recognizeLocalImage(String imagePath) async {
    calls++;
    if (calls == 1) return ['Paracetamol'];
    if (calls == 2) return ['500mg tablets'];
    throw StateError('Unreadable image');
  }
}

void main() {
  testWidgets('scan requires review and can be discarded without saving', (
    WidgetTester tester,
  ) async {
    final confirmed = <ReviewedMedicineScan>[];
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: SingleChildScrollView(
            child: MedicineScanFlow(
              images: MedicineImageAcquisition(_LocalImages()),
              scanner: MedicineScanCoordinator(ocr: _OfflineOcr()),
              onConfirmed: confirmed.add,
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('Gallery'));
    await tester.pumpAndSettle();
    expect(find.text('Review scanned medicine details'), findsOneWidget);
    expect(confirmed, isEmpty);

    await tester.ensureVisible(find.text('Discard scan'));
    await tester.tap(find.text('Discard scan'));
    await tester.pumpAndSettle();
    expect(find.text('Review scanned medicine details'), findsNothing);
    expect(confirmed, isEmpty);
  });
  testWidgets('confirmed scan is emitted once and draft is cleared', (
    WidgetTester tester,
  ) async {
    final confirmed = <ReviewedMedicineScan>[];
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: SingleChildScrollView(
            child: MedicineScanFlow(
              images: MedicineImageAcquisition(_LocalImages()),
              scanner: MedicineScanCoordinator(ocr: _OfflineOcr()),
              onConfirmed: confirmed.add,
            ),
          ),
        ),
      ),
    );

    await tester.tap(find.text('Gallery'));
    await tester.pumpAndSettle();
    expect(confirmed, isEmpty);

    await tester.ensureVisible(
      find.text('I have checked the medicine label and details'),
    );
    await tester.tap(
      find.text('I have checked the medicine label and details'),
    );
    await tester.pumpAndSettle();
    await tester.ensureVisible(find.text('Use reviewed details'));
    await tester.tap(find.text('Use reviewed details'));
    await tester.pumpAndSettle();

    expect(confirmed, hasLength(1));
    expect(confirmed.single.brandName, isNotEmpty);
    expect(find.text('Review scanned medicine details'), findsNothing);
    expect(find.text('Use reviewed details'), findsNothing);
  });
  testWidgets(
    'multiple local scans combine text, failed scan keeps draft, and edits require fresh approval',
    (tester) async {
      final confirmed = <ReviewedMedicineScan>[];
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              child: MedicineScanFlow(
                images: MedicineImageAcquisition(_LocalImages()),
                scanner: MedicineScanCoordinator(ocr: _MultiOcr()),
                onConfirmed: confirmed.add,
              ),
            ),
          ),
        ),
      );
      for (var i = 0; i < 3; i++) {
        await tester.ensureVisible(find.text('Gallery'));
        await tester.tap(find.text('Gallery'));
        await tester.pumpAndSettle();
      }
      expect(find.text('2/5'), findsOneWidget);
      expect(
        find.text('Unable to scan offline. Enter medicine details manually.'),
        findsOneWidget,
      );
      final fields = find.byType(TextField);
      expect(tester.widget<TextField>(fields.at(2)).controller!.text, '500mg');
      await tester.ensureVisible(find.byType(CheckboxListTile));
      await tester.tap(find.byType(CheckboxListTile));
      await tester.pumpAndSettle();
      await tester.ensureVisible(fields.at(2));
      await tester.enterText(fields.at(2), '250mg');
      await tester.pumpAndSettle();
      final use = find.widgetWithText(FilledButton, 'Use reviewed details');
      expect(tester.widget<FilledButton>(use).onPressed, isNull);
      await tester.ensureVisible(find.byType(CheckboxListTile));
      await tester.tap(find.byType(CheckboxListTile));
      await tester.pumpAndSettle();
      await tester.ensureVisible(use);
      await tester.tap(use);
      await tester.pumpAndSettle();
      expect(confirmed.single.strength, '250mg');
    },
  );
}
