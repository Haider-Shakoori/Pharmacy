import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_coordinator.dart';
import 'package:flutter_test/flutter_test.dart';

class FakeNativeOcr implements NativeMedicineOcr {
  FakeNativeOcr({
    this.available = true,
    this.lines = const ['ExampleMed', '250 mg Tablets', 'LOT: B1234'],
    this.throwOnRecognize = false,
  });
  final List<String> lines;
  final bool available;
  final bool throwOnRecognize;
  int calls = 0;

  @override
  Future<bool> get isAvailable async => available;

  @override
  Future<List<String>> recognizeLocalImage(String imagePath) async {
    calls++;
    if (throwOnRecognize) {
      throw StateError('native OCR failed');
    }
    return lines;
  }
}

void main() {
  test('uses native OCR and returns an unconfirmed draft', () async {
    final ocr = FakeNativeOcr();
    final draft = await MedicineScanCoordinator(ocr: ocr)
        .scanLocalImage('/local/medicine.jpg');
    expect(ocr.calls, 1);
    expect(draft.brandName, 'ExampleMed');
    expect(draft.strength, '250 mg');
    expect(draft.genericName, isNull);
  });

  test('combines multiple local images into one offline draft', () async {
    final ocr = FakeNativeOcr(lines: <String>['Paracetamol', '500 mg']);
    final draft = await MedicineScanCoordinator(ocr: ocr)
        .scanLocalImages(<String>['/local/front.jpg', '/local/side.jpg']);

    expect(ocr.calls, 2);
    expect(draft.brandName, 'Paracetamol');
    expect(draft.strength, '500 mg');
  });

  test('rejects an empty multi-image request before OCR', () async {
    final ocr = FakeNativeOcr();

    await expectLater(
      MedicineScanCoordinator(ocr: ocr).scanLocalImages(const <String>[]),
      throwsArgumentError,
    );
    expect(ocr.calls, 0);
  });

  test(
    'rejects any remote image in a multi-image request before OCR',
    () async {
      final ocr = FakeNativeOcr();

      await expectLater(
        MedicineScanCoordinator(ocr: ocr).scanLocalImages(<String>[
          '/local/front.jpg',
          'https://example.com/side.jpg',
        ]),
        throwsArgumentError,
      );
      expect(ocr.calls, 0);
    },
  );

  test('native multi-image OCR failure does not fall back to cloud', () async {
    final ocr = FakeNativeOcr(throwOnRecognize: true);

    await expectLater(
      MedicineScanCoordinator(ocr: ocr)
          .scanLocalImages(<String>['/local/front.jpg', '/local/side.jpg']),
      throwsA(isA<StateError>()),
    );
    expect(ocr.calls, 1);
  });

  test('does not invoke OCR when unavailable', () async {
    final ocr = FakeNativeOcr(available: false);
    await expectLater(
      MedicineScanCoordinator(ocr: ocr).scanLocalImage('/local/medicine.jpg'),
      throwsStateError,
    );
    expect(ocr.calls, 0);
  });

  test('rejects images without recognized text', () async {
    final ocr = FakeNativeOcr(lines: [' ', '']);
    await expectLater(
      MedicineScanCoordinator(ocr: ocr).scanLocalImage('/local/blank.jpg'),
      throwsStateError,
    );
    expect(ocr.calls, 1);
  });

  test('rejects remote URLs before invoking OCR', () async {
    final ocr = FakeNativeOcr();
    await expectLater(
      MedicineScanCoordinator(ocr: ocr)
          .scanLocalImage('https://example.com/medicine.jpg'),
      throwsArgumentError,
    );
    expect(ocr.calls, 0);
  });

  test('rejects relative paths without invoking OCR', () async {
    final ocr = FakeNativeOcr();
    await expectLater(
      MedicineScanCoordinator(ocr: ocr).scanLocalImage('image.jpg'),
      throwsArgumentError,
    );
    expect(ocr.calls, 0);
  });

  test('rejects empty image path without invoking OCR', () async {
    final ocr = FakeNativeOcr();
    await expectLater(
      MedicineScanCoordinator(ocr: ocr).scanLocalImage('  '),
      throwsArgumentError,
    );
    expect(ocr.calls, 0);
  });

  test('accepts local file URIs and rejects remote file authorities', () async {
    final localOcr = FakeNativeOcr();
    final draft = await MedicineScanCoordinator(ocr: localOcr)
        .scanLocalImage('file:///local/medicine.jpg');
    expect(draft.brandName, 'ExampleMed');
    expect(localOcr.calls, 1);

    final remoteOcr = FakeNativeOcr();
    await expectLater(
      MedicineScanCoordinator(ocr: remoteOcr)
          .scanLocalImage('file://server/share/medicine.jpg'),
      throwsArgumentError,
    );
    expect(remoteOcr.calls, 0);
  });
}
