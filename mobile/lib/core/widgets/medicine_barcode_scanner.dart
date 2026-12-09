import 'dart:async';

import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/localization/scanner_strings.dart';
import 'package:flutter/material.dart';
import 'package:mobile_scanner/mobile_scanner.dart';

class MedicineBarcodeScanner extends StatefulWidget {
  const MedicineBarcodeScanner({super.key});

  @override
  State<MedicineBarcodeScanner> createState() => _MedicineBarcodeScannerState();
}

class _MedicineBarcodeScannerState extends State<MedicineBarcodeScanner> {
  final MobileScannerController _controller = MobileScannerController(
    detectionSpeed: DetectionSpeed.noDuplicates,
  );
  bool _handled = false;

  Future<void> _enterCodeManually() async {
    final ScannerStrings sc = ScannerStrings.of(context);
    final TextEditingController input = TextEditingController();
    final String? code = await showDialog<String>(
      context: context,
      builder: (BuildContext dialogContext) => AlertDialog(
        title: Text(sc.enterCodeTitle),
        content: TextField(
          controller: input,
          autofocus: true,
          textInputAction: TextInputAction.done,
          decoration: InputDecoration(labelText: sc.barcodeOrQrValue),
          onSubmitted: (String value) =>
              Navigator.of(dialogContext).pop(value.trim()),
        ),
        actions: <Widget>[
          TextButton(
            onPressed: () => Navigator.of(dialogContext).pop(),
            child: Text(sc.cancel),
          ),
          FilledButton(
            onPressed: () => Navigator.of(dialogContext).pop(input.text.trim()),
            child: Text(sc.search),
          ),
        ],
      ),
    );
    input.dispose();
    if (!mounted || _handled || code == null || code.isEmpty) return;
    _handled = true;
    Navigator.of(context).pop(code);
  }

  Future<void> _toggleTorch() async {
    try {
      await _controller.toggleTorch();
    } on Object catch (error) {
      reportAppFailure(FailureArea.provider, error);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(content: Text(failureMessage(context, FailureKind.device))),
        );
      }
    }
  }

  @override
  void dispose() {
    unawaited(
      _controller.dispose().catchError((Object error) {
        reportAppFailure(FailureArea.provider, error);
      }),
    );
    super.dispose();
  }

  void _onDetect(BarcodeCapture capture) {
    if (!mounted || _handled || capture.barcodes.isEmpty) return;
    String? value;
    for (final Barcode barcode in capture.barcodes) {
      final String? candidate = barcode.rawValue;
      if (candidate != null && candidate.trim().isNotEmpty) {
        value = candidate.trim();
        break;
      }
    }
    if (value == null) return;
    _handled = true;
    Navigator.of(context).pop(value);
  }

  @override
  Widget build(BuildContext context) {
    final ScannerStrings sc = ScannerStrings.of(context);
    return Scaffold(
      appBar: AppBar(
        title: Text(sc.scanTitle),
        actions: <Widget>[
          IconButton(
            tooltip: sc.toggleFlash,
            onPressed: _toggleTorch,
            icon: const Icon(Icons.flashlight_on_outlined),
          ),
          IconButton(
            tooltip: sc.enterCodeManually,
            onPressed: _enterCodeManually,
            icon: const Icon(Icons.keyboard_outlined),
          ),
        ],
      ),
      body: Stack(
        children: <Widget>[
          MobileScanner(
            controller: _controller,
            onDetect: _onDetect,
            errorBuilder:
                (BuildContext context, MobileScannerException error) => Center(
                  child: Padding(
                    padding: const EdgeInsets.all(24),
                    child: Text(sc.cameraUnavailable(error.errorCode.name)),
                  ),
                ),
          ),
          Align(
            alignment: Alignment.bottomCenter,
            child: SafeArea(
              child: Padding(
                padding: const EdgeInsets.all(24),
                child: Card(
                  child: Padding(
                    padding: const EdgeInsets.all(14),
                    child: Text(sc.alignBarcode),
                  ),
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}
