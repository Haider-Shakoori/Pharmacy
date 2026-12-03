import 'offline_medicine_text_parser.dart';

/// Contract for platform-provided OCR that runs entirely on the device.
///
/// Implementations must work without connectivity or remote model downloads.
/// No cloud fallback is allowed; unsupported platforms must report unavailable.
abstract interface class NativeMedicineOcr {
  Future<bool> get isAvailable;

  /// Reads text from an image file stored locally on the device.
  Future<List<String>> recognizeLocalImage(String imagePath);
}

/// Optional AI enrichment is deliberately disabled in the initial release.
/// An implementation must never receive images or text without user opt-in.
abstract interface class MedicineAiEnrichment {
  Future<MedicineScanDraft> suggest(MedicineScanDraft draft);
}

class MedicineScanCoordinator {
  const MedicineScanCoordinator({
    required this.ocr,
    this.parser = const OfflineMedicineTextParser(),
  });

  final NativeMedicineOcr ocr;
  final OfflineMedicineTextParser parser;

  Future<MedicineScanDraft> scanLocalImage(
    String imagePath, {
    String? barcode,
  }) async {
    return scanLocalImages(<String>[imagePath], barcode: barcode);
  }

  /// Recognizes several local label images as one pharmacist-review draft.
  ///
  /// Images remain local and are processed sequentially through the bundled
  /// native OCR implementation. No cloud fallback or upload is permitted.
  Future<MedicineScanDraft> scanLocalImages(
    List<String> imagePaths, {
    String? barcode,
  }) async {
    if (imagePaths.isEmpty) {
      throw ArgumentError.value(imagePaths, 'imagePaths', 'Image required');
    }
    for (final String imagePath in imagePaths) {
      _validateLocalImagePath(imagePath);
    }
    if (!await ocr.isAvailable) {
      throw StateError('Native offline OCR is unavailable on this device');
    }

    final List<String> lines = <String>[];
    for (final String imagePath in imagePaths) {
      lines.addAll(await ocr.recognizeLocalImage(imagePath));
    }
    if (lines.every((line) => line.trim().isEmpty)) {
      throw StateError(
        'No medicine text was recognized; enter details manually',
      );
    }
    return parser.parse(lines, barcode: barcode);
  }

  void _validateLocalImagePath(String imagePath) {
    if (imagePath.trim().isEmpty) {
      throw ArgumentError.value(imagePath, 'imagePath', 'Image path required');
    }
    final uri = Uri.tryParse(imagePath.trim());
    if (uri == null ||
        (uri.hasScheme && uri.scheme != 'file') ||
        (uri.scheme == 'file' && uri.host.isNotEmpty) ||
        (uri.scheme.isEmpty && !imagePath.trim().startsWith('/')) ||
        (uri.scheme == 'file' && !uri.path.startsWith('/'))) {
      throw ArgumentError.value(
        imagePath,
        'imagePath',
        'Only local image paths are permitted',
      );
    }
  }
}
