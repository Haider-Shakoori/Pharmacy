import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/features/receipt/domain/offline_receipt.dart';
import 'package:businessos_pharmacy/features/receipt/presentation/offline_receipt_paper.dart';
import 'package:flutter/material.dart';
import 'package:flutter_thermal_printer/flutter_thermal_printer.dart';
import 'package:flutter_thermal_printer/utils/printer.dart';

class ReceiptPrintSheet extends StatefulWidget {
  const ReceiptPrintSheet({
    required this.receipt,
    required this.registration,
    super.key,
  });

  final OfflineReceipt receipt;
  final MobileRegistration registration;

  @override
  State<ReceiptPrintSheet> createState() => _ReceiptPrintSheetState();
}

class _ReceiptPrintSheetState extends State<ReceiptPrintSheet> {
  FlutterThermalPrinter? _printer;
  StreamSubscription<List<Printer>>? _subscription;
  List<Printer> _printers = <Printer>[];
  ReceiptPaperWidth _paperWidth = ReceiptPaperWidth.mm80;
  String? _workingPrinterId;
  String? _error;
  bool _scanning = false;

  String _message(String en, String fa, String ps) =>
      switch (Localizations.localeOf(context).languageCode) {
        'fa' => fa,
        'ps' => ps,
        _ => en,
      };

  void _report(Object error, StackTrace stack) {
    debugPrint('Receipt printer: ${error.runtimeType}\n$stack');
    if (!mounted) return;
    setState(() {
      _error = _message(
        'Sale saved. Printer unavailable. Check Bluetooth, permissions and printer connection, then try again.',
        'فروش ثبت شد. چاپگر در دسترس نیست. بلوتوث، اجازه‌ها و اتصال چاپگر را بررسی کنید.',
        'پلور ثبت شو. چاپګر نشته. بلوتوث، اجازې او اړیکه وګورئ او بیا هڅه وکړئ.',
      );
    });
  }

  // Opening a receipt must not initialize or scan native Bluetooth devices.
  // The cashier explicitly requests discovery with the Scan printers button.
  FlutterThermalPrinter _initializePrinter() {
    if (_printer case final existing?) return existing;
    final printer = FlutterThermalPrinter.instance;
    _printer = printer;
    _subscription = printer.devicesStream.listen(
      (List<Printer> printers) {
        if (!mounted) return;
        setState(() {
          _printers = printers
              .where(
                (Printer printer) =>
                    (printer.name?.trim().isNotEmpty ?? false) ||
                    (printer.address?.trim().isNotEmpty ?? false),
              )
              .toList(growable: false);
        });
      },
      onError: (Object error, StackTrace stack) => _report(error, stack),
    );
    return printer;
  }

  Future<void> _cleanup(
    StreamSubscription<List<Printer>>? subscription,
    FlutterThermalPrinter? printer,
  ) async {
    try {
      await subscription?.cancel();
    } on Object catch (error, stack) {
      debugPrint('Printer stream cleanup: ${error.runtimeType}\n$stack');
    }
    try {
      await printer?.stopScan();
    } on Object catch (error, stack) {
      debugPrint('Printer scan cleanup: ${error.runtimeType}\n$stack');
    }
  }

  @override
  void dispose() {
    unawaited(_cleanup(_subscription, _printer));
    super.dispose();
  }

  Future<void> _scan() async {
    if (!mounted || _scanning || _workingPrinterId != null) return;
    setState(() {
      _scanning = true;
      _error = null;
    });

    try {
      final printer = _initializePrinter();
      await printer.getPrinters(
        connectionTypes: <ConnectionType>[
          if (Theme.of(context).platform != TargetPlatform.iOS)
            ConnectionType.USB,
          ConnectionType.BLE,
          ConnectionType.NETWORK,
        ],
        androidUsesFineLocation: false,
      );
    } on Object catch (error, stack) {
      _report(error, stack);
    } finally {
      if (mounted) setState(() => _scanning = false);
    }
  }

  Future<void> _print(Printer printer) async {
    if (!mounted || _scanning || _workingPrinterId != null) return;
    final AppStrings strings = AppStrings.of(context);
    setState(() {
      _workingPrinterId = printer.deviceId;
      _error = null;
    });

    FlutterThermalPrinter? service;
    bool connected = false;
    try {
      service = _initializePrinter();
      connected = await service.connect(
        printer,
        connectionStabilizationDelay: const Duration(seconds: 2),
      );
      if (!connected) throw StateError(strings.receiptPrinterConnectFailed);
      if (!mounted) return;
      await service.printWidget(
        context,
        printer: printer,
        widget: OfflineReceiptPaper(
          receipt: widget.receipt,
          pharmacyName: widget.registration.tenantName,
          cashierName: widget.registration.userName,
          paperWidth: _paperWidth,
        ),
        paperSize: _paperWidth == ReceiptPaperWidth.mm58
            ? PaperSize.mm58
            : PaperSize.mm80,
        printOnBle: true,
        cutAfterPrinted: true,
      );
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(content: Text(strings.receiptPrinted)),
        );
      }
    } on Object catch (error, stack) {
      _report(error, stack);
    } finally {
      if (connected && service != null) {
        try {
          await service.disconnect(printer);
        } on Object catch (error, stack) {
          debugPrint('Printer disconnect: ${error.runtimeType}\n$stack');
        }
      }
      if (mounted) setState(() => _workingPrinterId = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    final AppStrings strings = AppStrings.of(context);

    return SafeArea(
      child: Padding(
        padding: EdgeInsets.fromLTRB(
          16,
          16,
          16,
          16 + MediaQuery.viewInsetsOf(context).bottom,
        ),
        child: SingleChildScrollView(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: <Widget>[
              Text(
                strings.receiptPrintTitle,
                style: Theme.of(context).textTheme.titleLarge
                    ?.copyWith(fontWeight: FontWeight.w800),
              ),
              const SizedBox(height: 4),
              Text('${strings.receiptNumber}: ${widget.receipt.displayNumber}'),
              const SizedBox(height: 16),
              SegmentedButton<ReceiptPaperWidth>(
                segments: <ButtonSegment<ReceiptPaperWidth>>[
                  ButtonSegment<ReceiptPaperWidth>(
                    value: ReceiptPaperWidth.mm58,
                    label: Text(strings.receiptPaper58),
                  ),
                  ButtonSegment<ReceiptPaperWidth>(
                    value: ReceiptPaperWidth.mm80,
                    label: Text(strings.receiptPaper80),
                  ),
                ],
                selected: <ReceiptPaperWidth>{_paperWidth},
                onSelectionChanged: (Set<ReceiptPaperWidth> value) {
                  setState(() {
                    _paperWidth = value.first;
                  });
                },
              ),
              const SizedBox(height: 12),
              OutlinedButton.icon(
                onPressed: _scanning || _workingPrinterId != null ? null : _scan,
                icon: const Icon(Icons.refresh_rounded),
                label: Text(
                  _scanning
                      ? strings.receiptScanning
                      : strings.receiptScanPrinters,
                ),
              ),
              if (_error != null) ...<Widget>[
                const SizedBox(height: 8),
                Text(
                  _error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
              ],
              const SizedBox(height: 8),
              if (_printers.isEmpty)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 20),
                  child: Text(strings.receiptNoPrinters),
                )
              else
                ..._printers.map(
                  (Printer printer) => Card(
                    child: ListTile(
                      leading: const Icon(Icons.print_rounded),
                      title: Text(
                        printer.name?.trim().isNotEmpty == true
                            ? printer.name!
                            : strings.receiptUnnamedPrinter,
                      ),
                      subtitle: Text(
                        <String>[
                          printer.connectionTypeString,
                          if (printer.address?.trim().isNotEmpty == true)
                            printer.address!,
                        ].join(' • '),
                      ),
                      trailing: FilledButton(
                        onPressed: _workingPrinterId == null && !_scanning
                            ? () => _print(printer)
                            : null,
                        child: _workingPrinterId == printer.deviceId
                            ? const SizedBox.square(
                                dimension: 18,
                                child: CircularProgressIndicator(
                                  strokeWidth: 2,
                                ),
                              )
                            : Text(strings.receiptPrint),
                      ),
                    ),
                  ),
                ),
              const SizedBox(height: 8),
              Text(
                strings.receiptPrintingHelp,
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ],
          ),
        ),
      ),
    );
  }
}
