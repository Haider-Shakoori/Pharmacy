import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_authorizer.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_verifier.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/localization/module_strings.dart';
import 'package:businessos_pharmacy/core/localization/scanner_strings.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/core/widgets/medicine_barcode_scanner.dart';
import 'package:businessos_pharmacy/features/catalog/data/offline_catalog_browser.dart';
import 'package:businessos_pharmacy/features/pos/data/held_sale_repository.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_catalog_repository.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_checkout_service.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:businessos_pharmacy/features/pos/domain/pos_payment_plan.dart';
import 'package:businessos_pharmacy/features/pos/domain/pos_search_gate.dart';
import 'package:businessos_pharmacy/features/receipt/data/offline_receipt_repository.dart';
import 'package:businessos_pharmacy/features/receipt/domain/offline_receipt.dart';
import 'package:businessos_pharmacy/features/receipt/presentation/receipt_print_sheet.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_ledger.dart';
import 'package:drift/drift.dart' hide Column;
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:url_launcher/url_launcher.dart';

class OfflinePosPanel extends ConsumerWidget {
  const OfflinePosPanel({this.openScannerOnEntry = false, super.key});

  final bool openScannerOnEntry;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final AppStrings strings = AppStrings.of(context);
    final AsyncValue<MobileRegistration?> registration = ref.watch(
      mobileRegistrationProvider,
    );

    return registration.when(
      loading: () => const Center(child: CircularProgressIndicator()),
      error: (Object error, StackTrace stackTrace) => AppErrorView(
        failure: classifyFailure(error),
        onRetry: () => ref.invalidate(mobileRegistrationProvider),
      ),
      data: (MobileRegistration? mobileRegistration) {
        if (mobileRegistration == null) {
          return Card(
            child: Padding(
              padding: const EdgeInsets.all(20),
              child: Text(strings.registrationRequired),
            ),
          );
        }

        if (!mobileRegistration.permissions.contains('pos.sell')) {
          return Card(
            child: Padding(
              padding: const EdgeInsets.all(20),
              child: Text(strings.posPermissionDenied),
            ),
          );
        }

        return ref
            .watch(pharmacyDatabaseProvider)
            .when(
              loading: () => const Center(child: CircularProgressIndicator()),
              error: (Object error, StackTrace stackTrace) => AppErrorView(
                failure: classifyFailure(error),
                // Do not dispose/reopen an active database from an error view.
              ),
              data: (PharmacyDatabase pharmacyDatabase) => _OfflinePosBody(
                key: ValueKey((pharmacyDatabase, mobileRegistration.userId)),
                database: pharmacyDatabase,
                secureStore: ref.read(secureStoreProvider),
                openScannerOnEntry: openScannerOnEntry,
                registration: mobileRegistration,
                registrationRepository: ref.read(
                  mobileRegistrationRepositoryProvider,
                ),
              ),
            );
      },
    );
  }
}

class _OfflinePosBody extends StatefulWidget {
  const _OfflinePosBody({
    required this.database,
    required this.secureStore,
    required this.openScannerOnEntry,
    super.key,
    required this.registration,
    required this.registrationRepository,
  });

  final PharmacyDatabase database;
  final SecureStore secureStore;
  final bool openScannerOnEntry;
  final MobileRegistration registration;
  final MobileRegistrationRepository registrationRepository;

  @override
  State<_OfflinePosBody> createState() => _OfflinePosBodyState();
}

class _OfflinePosBodyState extends State<_OfflinePosBody> {
  late final OfflinePosCatalogRepository _catalog;
  late final OfflinePosCheckoutService _checkout;
  late final OfflineReceiptRepository _receipts;
  final TextEditingController _searchController = TextEditingController();
  final PosSearchGate _searchGate = PosSearchGate();

  List<String> _locations = <String>[];
  List<OfflinePosCatalogItem> _results = <OfflinePosCatalogItem>[];
  final List<_CartEntry> _cart = <_CartEntry>[];
  List<OfflineReceipt> _recentReceipts = <OfflineReceipt>[];
  String? _locationId;
  late final HeldSaleRepository _heldRepository;
  List<HeldSale> _held = [];
  CustomerSnapshot? _customer;
  String _filter = 'all';
  Timer? _searchDebounce;
  bool _searching = false;
  bool _hasMore = false;
  bool _working = false;
  bool _loading = true;
  bool _entryScannerOpened = false;
  bool _checkingOut = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _catalog = OfflinePosCatalogRepository(widget.database);
    _receipts = OfflineReceiptRepository(widget.database);
    _heldRepository = HeldSaleRepository(
      widget.database,
      widget.registration.userId,
    );
    final OfflineLeaseAuthorizer leaseAuthorizer = OfflineLeaseAuthorizer(
      database: widget.database,
      secureStore: widget.secureStore,
      registrationRepository: widget.registrationRepository,
    );
    _checkout = OfflinePosCheckoutService(
      widget.database,
      standaloneAuthority: widget.registration.standalone
          ? StandaloneLedger.identity(widget.registration)
          : null,
      authorizeSyncedWalkInAdjustment: () async {
        final current = await widget.registrationRepository.load();
        return current != null &&
            current.tenantId == widget.registration.tenantId &&
            current.userId == widget.registration.userId &&
            current.activationId == widget.registration.activationId &&
            current.canSyncWalkInAdjustment;
      },
      authorizeTransaction: () async {
        final AppStrings strings = AppStrings.of(context);
        try {
          await leaseAuthorizer.assertCanTransact();
        } on OfflineLeaseException catch (error) {
          throw OfflinePosException(_leaseMessage(error, strings));
        }
      },
    );
    _load();
  }

  String _leaseMessage(OfflineLeaseException error, AppStrings strings) {
    return switch (error.code) {
      OfflineLeaseFailure.missing => strings.offlineLeaseMissing,
      OfflineLeaseFailure.invalid => strings.offlineLeaseInvalid,
      OfflineLeaseFailure.expired => strings.offlineLeaseExpired,
      OfflineLeaseFailure.clockRollback => strings.offlineLeaseClockError,
    };
  }

  @override
  void dispose() {
    _searchDebounce?.cancel();
    _searchController.dispose();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final List<String> locations = await _catalog.stockLocationIds();
      List<OfflineReceipt> recent = [];
      try {
        recent = await _receipts.recentCompleted();
      } catch (error, stack) {
        debugPrint("Recent receipt load failed: ${error.runtimeType}\n$stack");
      }
      final held = await _heldRepository.list();
      final String? selected = locations.isEmpty ? null : locations.first;

      if (!mounted) {
        return;
      }

      setState(() {
        _locations = locations;
        _recentReceipts = recent;
        _held = held;
        _locationId = selected;
        _loading = false;
      });

      if (selected != null) {
        await _search();
        if (mounted && widget.openScannerOnEntry && !_entryScannerOpened) {
          _entryScannerOpened = true;
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (mounted) _scanBarcode();
          });
        }
      }
    } on Object catch (error) {
      if (!mounted) {
        return;
      }
      setState(() {
        _loading = false;
        _error = error.toString();
      });
    }
  }

  Future<void> _search({bool more = false}) async {
    final int generation = _searchGate.begin();
    if (mounted) setState(() => _searching = true);
    final String? locationId = _locationId;
    if (locationId == null ||
        (_searchController.text.trim().isEmpty &&
            !widget.registration.showAvailableMedicines &&
            _filter == 'all')) {
      if (mounted) {
        setState(() {
          _results = <OfflinePosCatalogItem>[];
          _searching = false;
        });
      }
      return;
    }

    try {
      final List<OfflinePosCatalogItem> results = await _catalog.search(
        stockLocationId: locationId,
        query: _searchController.text,
        offset: more ? _results.length : 0,
        frequent: _filter == 'frequent',
        lowStockThreshold: _filter == 'low'
            ? widget.registration.lowStockThreshold
            : null,
      );

      if (!mounted || !_searchGate.isCurrent(generation)) {
        return;
      }
      setState(() {
        _results = more ? [..._results, ...results] : results;
        _hasMore = results.length == 30;
        _searching = false;
        _error = null;
      });
    } on Object catch (error) {
      if (!mounted || !_searchGate.isCurrent(generation)) {
        return;
      }
      setState(() {
        _searching = false;
        _error = error.toString();
      });
    }
  }

  Future<void> _scanBarcode() async {
    final String? code = await Navigator.of(context).push<String>(
      MaterialPageRoute<String>(
        builder: (BuildContext context) => const MedicineBarcodeScanner(),
      ),
    );
    if (!mounted || code == null || code.isEmpty) return;
    _searchDebounce?.cancel();
    _searchController.text = code;
    setState(() => _filter = 'all');
    await _search();
  }

  void _add(OfflinePosCatalogItem item) {
    if (_working || _checkingOut) return;
    final int index = _cart.indexWhere(
      (_CartEntry entry) => entry.item.medicineId == item.medicineId,
    );

    final nextQuantity = index < 0
        ? FixedDecimal.parse('1')
        : FixedDecimal.parse(_cart[index].quantity) + FixedDecimal.parse('1');
    if (nextQuantity.compareTo(item.availableQuantity) > 0) {
      setState(
        () => _error = _posText(
          context,
          'Not enough stock.',
          'موجودی کافی نیست.',
          'زېرمه بسنه نه کوي.',
        ),
      );
      return;
    }
    if (index < 0 && _cart.length >= 100) return;
    setState(() {
      _error = null;
      if (index >= 0) {
        final _CartEntry existing = _cart[index];
        final FixedDecimal next =
            FixedDecimal.parse(existing.quantity) + FixedDecimal.parse('1');
        existing.quantity = next.toString();
      } else {
        _cart.add(
          _CartEntry(
            item: item,
            quantity: '1.0000',
            unitPrice: item.salePrice.toString(),
            discount: '0.0000',
          ),
        );
      }
    });
  }

  Future<void> _edit(_CartEntry entry) async {
    final AppStrings strings = AppStrings.of(context);
    final TextEditingController quantity = TextEditingController(
      text: entry.quantity,
    );
    final TextEditingController price = TextEditingController(
      text: entry.unitPrice,
    );
    final TextEditingController discount = TextEditingController(
      text: entry.discount,
    );

    final bool? save = await showDialog<bool>(
      context: context,
      builder: (BuildContext context) {
        return AlertDialog(
          title: Text(entry.item.brandName),
          scrollable: true,
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: <Widget>[
              TextField(
                controller: quantity,
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: InputDecoration(labelText: strings.posQuantity),
              ),
              TextField(
                controller: price,
                enabled: widget.registration.permissions.contains(
                  'pos.price_override',
                ),
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: InputDecoration(labelText: strings.posUnitPrice),
              ),
              TextField(
                controller: discount,
                enabled: widget.registration.permissions.contains(
                  'pos.discount',
                ),
                keyboardType: const TextInputType.numberWithOptions(
                  decimal: true,
                ),
                decoration: InputDecoration(labelText: strings.posDiscount),
              ),
            ],
          ),
          actions: <Widget>[
            TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: Text(MaterialLocalizations.of(context).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: Text(strings.posEdit),
            ),
          ],
        );
      },
    );

    if (save == true && mounted) {
      try {
        final FixedDecimal parsedQuantity = FixedDecimal.parse(quantity.text);
        final FixedDecimal parsedPrice = FixedDecimal.parse(price.text);
        final FixedDecimal parsedDiscount = FixedDecimal.parse(discount.text);

        if (!parsedQuantity.isPositive ||
            parsedQuantity.compareTo(entry.item.availableQuantity) > 0 ||
            parsedPrice.isNegative ||
            parsedDiscount.isNegative ||
            parsedDiscount.compareTo(parsedQuantity.multiply(parsedPrice)) >
                0 ||
            (!widget.registration.permissions.contains('pos.price_override') &&
                parsedPrice != entry.item.salePrice) ||
            (!widget.registration.permissions.contains('pos.discount') &&
                parsedDiscount.isPositive)) {
          throw const FormatException('Invalid value.');
        }

        setState(() {
          entry.quantity = parsedQuantity.toString();
          entry.unitPrice = parsedPrice.toString();
          entry.discount = parsedDiscount.toString();
          _error = null;
        });
      } on FormatException {
        setState(() {
          _error = strings.posInvalidValue;
        });
      }
    }

    quantity.dispose();
    price.dispose();
    discount.dispose();
  }

  FixedDecimal get _total {
    FixedDecimal value = FixedDecimal.zero;

    for (final _CartEntry entry in _cart) {
      try {
        final FixedDecimal quantity = FixedDecimal.parse(entry.quantity);
        final FixedDecimal unitPrice = FixedDecimal.parse(entry.unitPrice);
        final FixedDecimal discount = FixedDecimal.parse(entry.discount);
        value += quantity.multiply(unitPrice) - discount;
      } on FormatException {
        return FixedDecimal.zero;
      }
    }

    return value;
  }

  List<OfflinePosLineInput> get _lines => [
    for (final entry in _cart)
      OfflinePosLineInput(
        medicineId: entry.item.medicineId,
        quantity: entry.quantity,
        unitPrice: entry.unitPrice,
        discountAmount: entry.discount,
      ),
  ];

  Future<void> _chooseCustomer() async {
    final choice = await Navigator.of(context).push<_CustomerChoice>(
      MaterialPageRoute(
        builder: (_) => _PosCustomerPicker(database: widget.database),
      ),
    );
    if (mounted && choice != null) setState(() => _customer = choice.customer);
  }

  Future<void> _showCartPanel() async {
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (sheetContext) => StatefulBuilder(
        builder: (sheetContext, updateSheet) {
          final strings = AppStrings.of(sheetContext);
          return SafeArea(
            child: SizedBox(
              height: MediaQuery.sizeOf(sheetContext).height * 0.72,
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 16),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      '${strings.posCart} (${_cart.length})',
                      style: Theme.of(sheetContext).textTheme.titleLarge,
                    ),
                    TextButton.icon(
                      icon: const Icon(Icons.person_outline),
                      label: Text(_customer?.name ?? strings.receiptWalkIn),
                      onPressed: () async {
                        await _chooseCustomer();
                        if (sheetContext.mounted) updateSheet(() {});
                      },
                    ),
                    Expanded(
                      child: ListView(
                        children: [
                          for (final entry in _cart)
                            Card(
                              child: ListTile(
                                title: Text(entry.item.brandName),
                                subtitle: Text(
                                  '${FixedDecimal.parse(entry.quantity).compact} × AFN ${FixedDecimal.parse(entry.unitPrice).compact}',
                                ),
                                onTap: () async {
                                  await _edit(entry);
                                  if (sheetContext.mounted) updateSheet(() {});
                                },
                                trailing: IconButton(
                                  tooltip: strings.posRemove,
                                  onPressed: () {
                                    setState(() => _cart.remove(entry));
                                    updateSheet(() {});
                                  },
                                  icon: const Icon(Icons.close),
                                ),
                              ),
                            ),
                          if (_cart.isNotEmpty)
                            Text(
                              _posText(
                                sheetContext,
                                'Drug interaction checking is not available. Pharmacist review is required.',
                                'بررسی تداخل دوا در دسترس نیست؛ بررسی داروساز ضروری است.',
                                'د درملو تداخل نه کتل کېږي؛ د درملپوه کتنه اړینه ده.',
                              ),
                            ),
                        ],
                      ),
                    ),
                    Text(
                      'AFN ${_total.compact}',
                      style: Theme.of(sheetContext).textTheme.headlineSmall,
                    ),
                    Row(
                      children: [
                        Expanded(
                          child: OutlinedButton(
                            onPressed: _cart.isEmpty
                                ? null
                                : () {
                                    Navigator.pop(sheetContext);
                                    _hold();
                                  },
                            child: Text(ModuleStrings.of(sheetContext).hold),
                          ),
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: FilledButton(
                            onPressed: _cart.isEmpty
                                ? null
                                : () {
                                    Navigator.pop(sheetContext);
                                    _openCheckout();
                                  },
                            child: Text(
                              _posText(
                                sheetContext,
                                'Checkout',
                                'پرداخت',
                                'تادیه',
                              ),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
            ),
          );
        },
      ),
    );
  }

  Future<void> _hold() async {
    final location = _locationId;
    if (location == null || _cart.isEmpty || _working || _checkingOut) return;
    setState(() => _working = true);
    try {
      await _heldRepository.hold(location, _lines, customerId: _customer?.id);
      if (!mounted) return;
      setState(() {
        _cart.clear();
        _customer = null;
        _error = null;
      });
      final holds = await _heldRepository.list();
      if (mounted) setState(() => _held = holds);
    } catch (error) {
      if (mounted) setState(() => _error = error.toString());
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _showHeld() async {
    final chosen = await showDialog<HeldSale>(
      context: context,
      builder: (context) => SimpleDialog(
        title: Text(
          _posText(context, 'Held sales', 'فروش‌های معلق', 'ځنډول شوي پلورونه'),
        ),
        children: [
          if (_cart.isNotEmpty)
            Padding(
              padding: const EdgeInsets.all(16),
              child: Text(
                _posText(
                  context,
                  'Hold or finish the current cart before resuming.',
                  'ابتدا سبد فعلی را معلق یا تکمیل کنید.',
                  'لومړی اوسنی پلور بشپړ یا وځنډوئ.',
                ),
              ),
            ),
          for (final sale in _held)
            ListTile(
              title: Text(
                '${sale.lines.length} ${AppStrings.of(context).posCart}',
              ),
              subtitle: Text(
                '${sale.location} · ${DateTime.fromMillisecondsSinceEpoch(sale.createdAt * 1000).toLocal()}',
              ),
              enabled: _cart.isEmpty,
              onTap: _cart.isEmpty ? () => Navigator.pop(context, sale) : null,
              trailing: IconButton(
                tooltip: AppStrings.of(context).posRemove,
                onPressed: () async {
                  final confirm = await showDialog<bool>(
                    context: context,
                    builder: (context) => AlertDialog(
                      title: Text(
                        _posText(
                          context,
                          'Discard held sale?',
                          'فروش معلق حذف شود؟',
                          'ځنډول شوی پلور ړنګ شي؟',
                        ),
                      ),
                      actions: [
                        TextButton(
                          onPressed: () => Navigator.pop(context, false),
                          child: Text(
                            MaterialLocalizations.of(context).cancelButtonLabel,
                          ),
                        ),
                        FilledButton(
                          onPressed: () => Navigator.pop(context, true),
                          child: Text(
                            MaterialLocalizations.of(context).okButtonLabel,
                          ),
                        ),
                      ],
                    ),
                  );
                  if (confirm == true && context.mounted) {
                    Navigator.pop(context);
                    try {
                      await _heldRepository.remove(sale.key);
                      final holds = await _heldRepository.list();
                      if (mounted) setState(() => _held = holds);
                    } catch (error) {
                      if (mounted) setState(() => _error = error.toString());
                    }
                  }
                },
                icon: const Icon(Icons.delete_outline),
              ),
            ),
        ],
      ),
    );
    if (!mounted || chosen == null || _cart.isNotEmpty) return;
    setState(() => _working = true);
    try {
      if (!_locations.contains(chosen.location)) {
        throw const FormatException('Stock location is no longer available.');
      }
      final restored = <_CartEntry>[];
      for (final line in chosen.lines) {
        final items = await _catalog.search(
          stockLocationId: chosen.location,
          medicineId: line.medicineId,
          limit: 1,
        );
        if (items.isEmpty ||
            FixedDecimal.parse(line.quantity)
                    .compareTo(items.single.availableQuantity) >
                0) {
          throw const FormatException(
            'A held item is no longer available in the requested quantity.',
          );
        }
        restored.add(
          _CartEntry(
            item: items.single,
            quantity: line.quantity,
            unitPrice:
                widget.registration.permissions.contains('pos.price_override')
                ? line.unitPrice
                : items.single.salePrice.toString(),
            discount: widget.registration.permissions.contains('pos.discount')
                ? line.discountAmount
                : '0',
          ),
        );
      }
      CustomerSnapshot? customer;
      if (chosen.customerId != null) {
        final record =
            await (widget.database.select(widget.database.localCustomers)
                  ..where(
                    (t) =>
                        t.id.equals(chosen.customerId!) &
                        t.isDeleted.equals(false),
                  ))
                .getSingleOrNull();
        if (record == null) {
          throw const FormatException('Held customer is no longer available.');
        }
        customer = CustomerSnapshot(
          id: record.id,
          name: record.name,
          phone: record.phone ?? '',
          balance: record.balance,
        );
      }
      if (!mounted) return;
      if (!await _heldRepository.remove(chosen.key)) {
        throw const FormatException(
          'This held sale was already resumed or removed.',
        );
      }
      if (!mounted) return;
      setState(() {
        _locationId = chosen.location;
        _cart.addAll(restored);
        _customer = customer;
        _held = _held.where((sale) => sale.key != chosen.key).toList();
        _results = [];
        _error = null;
      });
      await _search();
    } catch (error) {
      if (mounted) setState(() => _error = error.toString());
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _openCheckout() async {
    final location = _locationId;
    if (_working || _checkingOut || _cart.isEmpty || location == null) {
      return;
    }
    setState(() {
      _working = true;
      _error = null;
    });
    try {
      final fresh = <_CartEntry>[];
      for (final entry in _cart) {
        final items = await _catalog.search(
          stockLocationId: location,
          medicineId: entry.item.medicineId,
          limit: 1,
        );
        if (items.isEmpty ||
            FixedDecimal.parse(entry.quantity)
                    .compareTo(items.single.availableQuantity) >
                0) {
          throw const FormatException(
            'Stock changed. Review the cart before checkout.',
          );
        }
        final item = items.single;
        fresh.add(
          _CartEntry(
            item: item,
            quantity: entry.quantity,
            unitPrice:
                widget.registration.permissions.contains('pos.price_override')
                ? entry.unitPrice
                : item.salePrice.toString(),
            discount: entry.discount,
          ),
        );
      }
      if (!mounted) return;
      setState(() {
        _cart
          ..clear()
          ..addAll(fresh);
      });
      final allowAdjustment =
          widget.registration.permissions.contains('pos.price_override') &&
          (widget.registration.standalone
              ? await OfflinePosCheckoutService.walkInEnabled(widget.database)
              : widget.registration.canSyncWalkInAdjustment);
      if (!mounted) return;
      final choice = await Navigator.of(context).push<_CheckoutChoice>(
        MaterialPageRoute(
          builder: (_) => _CheckoutPage(
            cart: List<_CartEntry>.unmodifiable(_cart),
            customer: _customer,
            database: widget.database,
            allowAdjustment: allowAdjustment,
            allowCredit:
                widget.registration.supportsCreditSales &&
                widget.registration.allowCreditSales,
          ),
        ),
      );
      if (!mounted) return;
      if (choice == null) return;
      setState(() => _customer = choice.customer);
      if (choice.hold) {
        setState(() => _working = false);
        await _hold();
      } else {
        await _complete(choice);
      }
    } catch (error) {
      reportAppFailure(FailureArea.checkout, error);
      if (mounted) {
        setState(
          () => _error = failureMessage(context, classifyFailure(error)),
        );
      }
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _complete(_CheckoutChoice choice) async {
    final location = _locationId;
    if (_checkingOut ||
        location == null ||
        _cart.isEmpty ||
        choice.plan == null) {
      return;
    }
    final strings = AppStrings.of(context);
    setState(() {
      _checkingOut = true;
      _error = null;
    });
    OfflinePosCheckoutResult result;
    try {
      final current = await widget.registrationRepository.load();
      if (current == null ||
          current.standalone != widget.registration.standalone ||
          current.tenantId != widget.registration.tenantId ||
          current.userId != widget.registration.userId ||
          current.activationId != widget.registration.activationId ||
          current.deviceId != widget.registration.deviceId) {
        throw const OfflinePosException("Registration changed. Reopen POS.");
      }
      if (!mounted) return;
      result = await _checkout.checkout(
        OfflinePosCheckoutRequest(
          stockLocationId: location,
          cashierUserId: widget.registration.userId,
          permissions: current.permissions.toSet(),
          allowCredit: current.supportsCreditSales && current.allowCreditSales,
          customerId: _customer?.id,
          lines: _lines,
          payments: choice.plan!.payments,
          prescriptionReference: choice.prescriptionReference,
          walkInTotal: choice.walkInTotal,
        ),
      );
    } catch (error) {
      reportAppFailure(FailureArea.checkout, error);
      if (mounted) {
        setState(() {
          _checkingOut = false;
          _error = error is OfflinePosException
              ? error.message
              : _posText(
                  context,
                  'Checkout could not be confirmed. Review Recent receipts before trying again.',
                  'ثبت فروش تأیید نشد. پیش از تلاش دوباره، رسیدهای اخیر را بررسی کنید.',
                  'پلور تایید نه شو. له بیا هڅې مخکې وروستي رسیدونه وګورئ.',
                );
        });
      }
      return;
    }
    // The sale has committed. Clear it BEFORE receipt lookup/printing/sharing,
    // so a post-commit failure cannot cause an accidental second sale.
    if (!mounted) return;
    setState(() {
      _cart.clear();
      _customer = null;
    });
    try {
      ScaffoldMessenger.maybeOf(context)?.showSnackBar(
        SnackBar(
          content: Text(
            widget.registration.standalone
                ? _posText(
                    context,
                    'Sale posted locally',
                    'فروش محلی ثبت شد',
                    'پلور ځايي ثبت شو',
                  )
                : '${strings.posSaleSaved} · ${strings.posSyncPending}',
          ),
        ),
      );
      final receipt = await _receipts.find(result.saleLocalId);
      final recent = await _receipts.recentCompleted();
      if (!mounted) return;
      setState(() => _recentReceipts = recent);
      await _search();
      if (receipt == null) throw StateError('Receipt unavailable.');
      if (mounted && choice.share) await _shareReceipt(receipt);
      if (mounted && choice.print) await _showReceipt(receipt);
    } on Object catch (error) {
      reportAppFailure(FailureArea.receipt, error);
      if (mounted) {
        setState(
          () => _error = _posText(
            context,
            'Sale saved. Receipt action failed; reopen Recent receipts.',
            'فروش ثبت شد. عملیات رسید ناکام بود؛ رسیدهای اخیر را باز کنید.',
            'پلور ثبت شو. د رسید کار ناکام شو؛ وروستي رسیدونه خلاص کړئ.',
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _checkingOut = false);
    }
  }

  Future<void> _receiptAction(Future<void> Function() action) async {
    if (!mounted || _working || _checkingOut) return;
    setState(() {
      _working = true;
      _error = null;
    });
    try {
      await action();
    } on Object catch (error) {
      reportAppFailure(FailureArea.receipt, error);
      if (mounted) {
        setState(
          () => _error = _posText(
            context,
            'Sale saved. Receipt action failed; try again from Recent receipts.',
            'فروش ثبت شد. عملیات رسید ناکام بود؛ از رسیدهای اخیر دوباره تلاش کنید.',
            'پلور ثبت شو. د رسید کار ناکام شو؛ له وروستیو رسیدونو بیا هڅه وکړئ.',
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _working = false);
    }
  }

  Future<void> _shareReceipt(OfflineReceipt receipt) async {
    final s = AppStrings.of(context);
    final text = [
      widget.registration.tenantName,
      '${s.receiptNumber}: ${receipt.displayNumber}',
      '${s.receiptBusinessDate}: ${receipt.businessDate}',
      for (final line in receipt.lines)
        '${line.medicineName} × ${line.quantity.compact} · AFN ${line.lineTotal.compact}',
      '${s.receiptTotal}: AFN ${receipt.total.compact}',
      '${s.receiptPaid}: AFN ${receipt.tenderedAmount.compact}',
      if (receipt.creditAmount.isPositive)
        '${_posText(context, "Credit", "قرض", "پور")}: AFN ${receipt.creditAmount.compact}',
      '${s.receiptChange}: AFN ${receipt.changeAmount.compact}',
    ].join('\n');
    final url = Uri.https('wa.me', '/', {'text': text});
    var opened = false;
    try {
      opened = await launchUrl(url, mode: LaunchMode.externalApplication);
    } catch (_) {}
    if (!opened && mounted) {
      await Clipboard.setData(ClipboardData(text: text));
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              _posText(
                context,
                'Receipt copied; share it manually.',
                'رسید کاپی شد؛ آن را دستی ارسال کنید.',
                'رسید کاپي شو؛ په لاس یې ولېږئ.',
              ),
            ),
          ),
        );
      }
    }
  }

  Future<void> _showReceipt(OfflineReceipt receipt) =>
      showModalBottomSheet<void>(
        context: context,
        isScrollControlled: true,
        showDragHandle: true,
        builder: (_) => ReceiptPrintSheet(
          receipt: receipt,
          registration: widget.registration,
        ),
      );

  @override
  Widget build(BuildContext context) {
    final strings = AppStrings.of(context);
    final s = ModuleStrings.of(context);
    final sc = ScannerStrings.of(context);
    final busy = _working || _checkingOut;
    if (_loading) return const Center(child: CircularProgressIndicator());
    if (_locations.isEmpty) {
      return DarmaltoonCard(child: Text(_error ?? strings.posNoLocalStock));
    }
    final threshold = FixedDecimal.parse(
      widget.registration.lowStockThreshold.toString(),
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Expanded(
          child: ListView(
            padding: const EdgeInsets.only(bottom: 12),
            children: [
              Row(
                children: [
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        TextButton.icon(
                          onPressed: busy ? null : _chooseCustomer,
                          icon: const Icon(Icons.person_outline, size: 18),
                          label: Text(_customer?.name ?? strings.receiptWalkIn),
                        ),
                        Text(
                          _posText(
                            context,
                            'New sale',
                            'فروش جدید',
                            'نوی پلور',
                          ),
                          style: Theme.of(context).textTheme.headlineSmall
                              ?.copyWith(fontWeight: FontWeight.w800),
                        ),
                      ],
                    ),
                  ),
                  OutlinedButton.icon(
                    onPressed: busy || _held.isEmpty ? null : _showHeld,
                    icon: const Icon(Icons.pause_circle_outline),
                    label: Text('${s.hold} ${_held.length}'),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              Row(
                children: [
                  Expanded(
                    child: TextField(
                      controller: _searchController,
                      enabled: !busy,
                      decoration: InputDecoration(
                        hintText: strings.posSearchHint,
                        prefixIcon: const Icon(Icons.search),
                        isDense: true,
                      ),
                      textInputAction: TextInputAction.search,
                      onChanged: (_) {
                        _searchDebounce?.cancel();
                        _searchGate.invalidate();
                        setState(() {
                          _searching = true;
                          _results = [];
                        });
                        _searchDebounce = Timer(
                          const Duration(milliseconds: 250),
                          _search,
                        );
                      },
                      onSubmitted: (_) {
                        _searchDebounce?.cancel();
                        _search();
                      },
                    ),
                  ),
                  const SizedBox(width: 8),
                  IconButton.filled(
                    tooltip: sc.scanBarcodeTooltip,
                    onPressed: busy ? null : _scanBarcode,
                    icon: const Icon(Icons.qr_code_scanner),
                  ),
                ],
              ),
              const SizedBox(height: 8),
              DropdownButtonFormField<String>(
                key: ValueKey(_locationId),
                initialValue: _locationId,
                isExpanded: true,
                decoration: InputDecoration(
                  labelText: strings.posLocation,
                  isDense: true,
                ),
                items: [
                  for (final id in _locations)
                    DropdownMenuItem(
                      value: id,
                      child: Text(id, overflow: TextOverflow.ellipsis),
                    ),
                ],
                onChanged: busy || _cart.isNotEmpty
                    ? null
                    : (value) {
                        if (value == null || value == _locationId) return;
                        _searchGate.invalidate();
                        setState(() {
                          _locationId = value;
                          _results = [];
                        });
                        _search();
                      },
              ),
              const SizedBox(height: 8),
              Wrap(
                spacing: 8,
                children: [
                  for (final option in [
                    ('all', _posText(context, 'All', 'همه', 'ټول')),
                    (
                      'frequent',
                      _posText(context, 'Frequent', 'پرفروش', 'ډېر پلورل شوي'),
                    ),
                    ('low', s.lowStock),
                  ])
                    ChoiceChip(
                      label: Text(option.$2),
                      selected: _filter == option.$1,
                      onSelected: busy
                          ? null
                          : (_) {
                              setState(() {
                                _filter = option.$1;
                                _results = [];
                              });
                              _search();
                            },
                    ),
                ],
              ),
              if (_searching) const LinearProgressIndicator(),
              if (_hasMore && !_searching && _results.isNotEmpty)
                TextButton(
                  onPressed: busy ? null : () => _search(more: true),
                  child: Text(
                    _posText(
                      context,
                      'Load more medicines',
                      'دواهای بیشتر',
                      'نور درمل',
                    ),
                  ),
                ),
              if (!_searching && _results.isEmpty)
                Padding(
                  padding: const EdgeInsets.all(12),
                  child: Text(s.noMedicinesMatch),
                ),
              if (_results.isNotEmpty) ...[
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 10),
                  child: Text(
                    _searchController.text.trim().isEmpty
                        ? _posText(
                            context,
                            'Available medicines',
                            'دواهای موجود',
                            'شته درمل',
                          )
                        : _posText(
                            context,
                            'Search results',
                            'نتایج جستجو',
                            'د لټون پایلې',
                          ),
                    style: Theme.of(context).textTheme.titleMedium
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                ),
                LayoutBuilder(
                  builder: (context, constraints) {
                    final columns = (constraints.maxWidth / 170)
                        .floor()
                        .clamp(1, 5)
                        .toInt();
                    final textScale = MediaQuery.textScalerOf(context)
                        .scale(1)
                        .clamp(1.0, 2.0)
                        .toDouble();
                    return GridView.builder(
                      key: const ValueKey('pos-medicine-grid'),
                      shrinkWrap: true,
                      physics: const NeverScrollableScrollPhysics(),
                      itemCount: _results.length,
                      gridDelegate: SliverGridDelegateWithFixedCrossAxisCount(
                        crossAxisCount: columns,
                        mainAxisExtent: 174.0 + (textScale - 1) * 95.0,
                        crossAxisSpacing: 8,
                        mainAxisSpacing: 8,
                      ),
                      itemBuilder: (context, index) {
                        final item = _results[index];
                        final low =
                            item.availableQuantity.compareTo(threshold) <= 0;
                        final enabled = !busy && !_searching;
                        final accent = low
                            ? AppColors.warning
                            : AppColors.primary;
                        return Card(
                          margin: EdgeInsets.zero,
                          elevation: 0,
                          clipBehavior: Clip.antiAlias,
                          shape: RoundedRectangleBorder(
                            borderRadius: BorderRadius.circular(14),
                            side: BorderSide(
                              color: AppColors.primary.withValues(alpha: 0.18),
                            ),
                          ),
                          child: InkWell(
                            onTap: enabled ? () => _add(item) : null,
                            child: Padding(
                              padding: const EdgeInsets.all(10),
                              child: Column(
                                crossAxisAlignment: CrossAxisAlignment.start,
                                children: [
                                  Row(
                                    children: [
                                      const CircleAvatar(
                                        radius: 16,
                                        backgroundColor:
                                            AppColors.primaryContainer,
                                        foregroundColor: AppColors.primary,
                                        child: Icon(
                                          Icons.medication_outlined,
                                          size: 18,
                                        ),
                                      ),
                                      const SizedBox(width: 6),
                                      Expanded(
                                        child: Text(
                                          low
                                              ? s.lowStock
                                              : strings.posAvailable,
                                          maxLines: 1,
                                          overflow: TextOverflow.ellipsis,
                                          textAlign: TextAlign.end,
                                          style: TextStyle(
                                            color: accent,
                                            fontSize: 10,
                                            fontWeight: FontWeight.w700,
                                          ),
                                        ),
                                      ),
                                    ],
                                  ),
                                  const SizedBox(height: 7),
                                  Text(
                                    item.brandName,
                                    maxLines: 2,
                                    overflow: TextOverflow.ellipsis,
                                    style: const TextStyle(
                                      fontWeight: FontWeight.w800,
                                      fontSize: 13,
                                    ),
                                  ),
                                  if (item.genericName?.isNotEmpty == true)
                                    Text(
                                      item.genericName!,
                                      maxLines: 1,
                                      overflow: TextOverflow.ellipsis,
                                      style: Theme.of(context)
                                          .textTheme
                                          .bodySmall,
                                    ),
                                  Text(
                                    '${item.availableQuantity.compact} ${item.saleUnit}',
                                    maxLines: 1,
                                    overflow: TextOverflow.ellipsis,
                                    style: TextStyle(
                                      color: accent,
                                      fontSize: 11,
                                    ),
                                  ),
                                  const Spacer(),
                                  Row(
                                    children: [
                                      Expanded(
                                        child: Text(
                                          'AFN ${item.salePrice.compact}',
                                          maxLines: 1,
                                          overflow: TextOverflow.ellipsis,
                                          style: const TextStyle(
                                            color: AppColors.primary,
                                            fontWeight: FontWeight.w800,
                                          ),
                                        ),
                                      ),
                                      IconButton.filled(
                                        key: ValueKey(
                                          'pos-add-${item.medicineId}',
                                        ),
                                        tooltip: strings.posAdd,
                                        visualDensity: VisualDensity.compact,
                                        onPressed: enabled
                                            ? () => _add(item)
                                            : null,
                                        icon: const Icon(Icons.add, size: 18),
                                      ),
                                    ],
                                  ),
                                ],
                              ),
                            ),
                          ),
                        );
                      },
                    );
                  },
                ),
              ],
              if (_recentReceipts.isNotEmpty)
                ExpansionTile(
                  title: Text(strings.receiptRecent),
                  children: [
                    for (final receipt in _recentReceipts)
                      ListTile(
                        title: Text(receipt.displayNumber),
                        subtitle: Text(
                          'AFN ${receipt.total.compact} · ${receipt.businessDate}',
                        ),
                        trailing: Wrap(
                          children: [
                            IconButton(
                              tooltip: strings.receiptPrint,
                              onPressed: busy
                                  ? null
                                  : () => _receiptAction(
                                      () => _showReceipt(receipt),
                                    ),
                              icon: const Icon(Icons.print_outlined),
                            ),
                            IconButton(
                              tooltip: _posText(
                                context,
                                'Share on WhatsApp',
                                'ارسال در واتساپ',
                                'په واټس‌اپ شریکول',
                              ),
                              onPressed: busy
                                  ? null
                                  : () => _receiptAction(
                                      () => _shareReceipt(receipt),
                                    ),
                              icon: const Icon(Icons.share_outlined),
                            ),
                          ],
                        ),
                      ),
                  ],
                ),
              if (_error != null)
                Text(
                  _error!,
                  style: TextStyle(color: Theme.of(context).colorScheme.error),
                ),
            ],
          ),
        ),
        DarmaltoonCard(
          padding: const EdgeInsets.all(12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              TextButton(
                key: const ValueKey('pos-open-cart'),
                onPressed: busy ? null : _showCartPanel,
                child: Row(
                  children: [
                    const Icon(Icons.shopping_cart_outlined),
                    const SizedBox(width: 8),
                    Expanded(child: Text('${_cart.length} ${strings.posCart}')),
                    Text(
                      'AFN ${_total.compact}',
                      style: Theme.of(context).textTheme.titleLarge
                          ?.copyWith(fontWeight: FontWeight.w900),
                    ),
                    const Icon(Icons.keyboard_arrow_up),
                  ],
                ),
              ),
              const SizedBox(height: 8),
              Row(
                children: [
                  Expanded(
                    child: OutlinedButton(
                      onPressed: busy || _cart.isEmpty ? null : _hold,
                      child: Text(s.hold),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    flex: 2,
                    child: FilledButton(
                      onPressed: busy || _cart.isEmpty ? null : _openCheckout,
                      child: Text(
                        busy
                            ? strings.saving
                            : _posText(context, 'Charge', 'پرداخت', 'تادیه'),
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ],
    );
  }
}

String _posText(BuildContext context, String en, String fa, String ps) =>
    switch (Localizations.localeOf(context).languageCode) {
      'fa' => fa,
      'ps' => ps,
      _ => en,
    };

class _CartEntry {
  _CartEntry({
    required this.item,
    required this.quantity,
    required this.unitPrice,
    required this.discount,
  });
  final OfflinePosCatalogItem item;
  String quantity;
  String unitPrice;
  String discount;
  FixedDecimal get subtotal =>
      FixedDecimal.parse(quantity).multiply(FixedDecimal.parse(unitPrice));
  FixedDecimal get lineTotal => subtotal - FixedDecimal.parse(discount);
}

class _CheckoutChoice {
  const _CheckoutChoice({
    this.plan,
    this.hold = false,
    this.print = false,
    this.share = false,
    this.customer,
    this.prescriptionReference,
    this.walkInTotal,
  });
  final String? prescriptionReference;
  final String? walkInTotal;
  final PosPaymentPlan? plan;
  final bool hold;
  final bool print;
  final bool share;
  final CustomerSnapshot? customer;
}

class _CheckoutPage extends StatefulWidget {
  const _CheckoutPage({
    required this.cart,
    required this.customer,
    required this.database,
    required this.allowCredit,
    this.allowAdjustment = false,
  });
  final List<_CartEntry> cart;
  final CustomerSnapshot? customer;
  final PharmacyDatabase database;
  final bool allowCredit;
  final bool allowAdjustment;
  @override
  State<_CheckoutPage> createState() => _CheckoutPageState();
}

class _CheckoutPageState extends State<_CheckoutPage> {
  final cash = TextEditingController();
  final bank = TextEditingController();
  final mobile = TextEditingController();
  final prescription = TextEditingController();
  bool get requiresPrescription =>
      widget.cart.any((line) => line.item.prescriptionRequired == true);
  PosTender tender = PosTender.cash;
  CustomerSnapshot? selectedCustomer;
  bool print = true;
  bool share = false;
  bool adjustWalkIn = false;
  String? error;
  FixedDecimal get subtotal =>
      widget.cart.fold(FixedDecimal.zero, (sum, entry) => sum + entry.subtotal);
  FixedDecimal get discount => widget.cart.fold(
    FixedDecimal.zero,
    (sum, entry) => sum + FixedDecimal.parse(entry.discount),
  );
  FixedDecimal get originalTotal => subtotal - discount;
  bool get canAdjust =>
      widget.allowAdjustment &&
      selectedCustomer == null &&
      tender == PosTender.cash;
  FixedDecimal? get adjustedTotal {
    if (!canAdjust || !adjustWalkIn) return null;
    try {
      final value = FixedDecimal.parse(cash.text);
      return value.compareTo(originalTotal) >= 0 &&
              value.compareTo(FixedDecimal.parse('999999999999')) <= 0
          ? value
          : null;
    } on FormatException {
      return null;
    }
  }

  FixedDecimal get total => adjustedTotal ?? originalTotal;
  bool get validCart =>
      widget.cart.isNotEmpty &&
      widget.cart.every((line) => !line.lineTotal.isNegative);
  @override
  void initState() {
    super.initState();
    cash.text = total.compact;
    selectedCustomer = widget.customer;
  }

  @override
  void dispose() {
    cash.dispose();
    bank.dispose();
    mobile.dispose();
    prescription.dispose();
    super.dispose();
  }

  PosPaymentPlan? get plan {
    try {
      if (!validCart ||
          (adjustWalkIn && (!canAdjust || adjustedTotal == null)) ||
          (tender == PosTender.credit &&
              (!widget.allowCredit || selectedCustomer == null))) {
        return null;
      }
      return PosPaymentPlan.calculate(
        tender: tender,
        total: total,
        cash: cash.text,
        bank: bank.text,
        mobile: mobile.text,
      );
    } on FormatException {
      return null;
    }
  }

  void _select(PosTender value) {
    setState(() {
      adjustWalkIn = false;
      tender = value;
      cash.text = value == PosTender.cash ? total.compact : '';
      bank.text = value == PosTender.bank ? total.compact : '';
      mobile.text = value == PosTender.mobile ? total.compact : '';
      error = null;
    });
  }

  void _quantity(_CartEntry line, int delta) {
    final next =
        FixedDecimal.parse(line.quantity) +
        FixedDecimal.parse(delta.toString());
    if (!next.isPositive ||
        next.compareTo(line.item.availableQuantity) > 0 ||
        next
                .multiply(FixedDecimal.parse(line.unitPrice))
                .compareTo(FixedDecimal.parse(line.discount)) <
            0) {
      return;
    }
    setState(() {
      line.quantity = next.toString();
      adjustWalkIn = false;
      error = null;
    });
  }

  Widget _amountField(TextEditingController controller, String label) =>
      Padding(
        padding: const EdgeInsets.only(bottom: 8),
        child: TextField(
          controller: controller,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          decoration: InputDecoration(labelText: label, prefixText: 'AFN '),
          onChanged: (_) => setState(() => error = null),
        ),
      );

  @override
  Widget build(BuildContext context) {
    final a = AppStrings.of(context);
    final s = ModuleStrings.of(context);
    final currentPlan = plan;
    return Scaffold(
      appBar: AppBar(
        title: Text(
          _posText(context, 'Checkout', 'پرداخت فروش', 'د پلور تادیه'),
        ),
      ),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Expanded(
                child: ListView(
                  key: const ValueKey('pos-checkout-scroll'),
                  children: [
                    DarmaltoonCard(
                      child: Row(
                        children: [
                          const CircleAvatar(child: Icon(Icons.person)),
                          const SizedBox(width: 12),
                          Expanded(
                            child: Text(
                              selectedCustomer?.name ?? a.receiptWalkIn,
                              style: const TextStyle(
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 12),
                    DarmaltoonCard(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          for (final line in widget.cart) ...[
                            Text(
                              line.item.brandName,
                              style: const TextStyle(
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                            Builder(
                              builder: (context) {
                                var remaining = FixedDecimal.parse(
                                  line.quantity,
                                );
                                final details = <String>[];
                                for (final batch in line.item.batches) {
                                  if (!remaining.isPositive) break;
                                  final take =
                                      batch.available.compareTo(remaining) < 0
                                      ? batch.available
                                      : remaining;
                                  details.add(
                                    'FEFO ${batch.number} × ${take.compact} · ${batch.expiresAt == null ? '—' : MaterialLocalizations.of(context).formatShortDate(batch.expiresAt!)}',
                                  );
                                  remaining -= take;
                                }
                                return Text(
                                  details.join('\n'),
                                  style: Theme.of(context).textTheme.bodySmall,
                                );
                              },
                            ),
                            Wrap(
                              crossAxisAlignment: WrapCrossAlignment.center,
                              spacing: 8,
                              children: [
                                IconButton.outlined(
                                  tooltip: s.decreaseQuantity,
                                  onPressed: () => _quantity(line, -1),
                                  icon: const Icon(Icons.remove),
                                ),
                                Text(FixedDecimal.parse(line.quantity).compact),
                                IconButton.outlined(
                                  tooltip: s.increaseQuantity,
                                  onPressed: () => _quantity(line, 1),
                                  icon: const Icon(Icons.add),
                                ),
                                Text(
                                  'AFN ${line.lineTotal.compact}',
                                  style: const TextStyle(
                                    fontWeight: FontWeight.w800,
                                  ),
                                ),
                                TextButton(
                                  onPressed: () async {
                                    final choice = await Navigator.of(context)
                                        .push<_CustomerChoice>(
                                          MaterialPageRoute(
                                            builder: (_) => _PosCustomerPicker(
                                              database: widget.database,
                                            ),
                                          ),
                                        );
                                    if (mounted && choice != null) {
                                      setState(() {
                                        adjustWalkIn = false;
                                        selectedCustomer = choice.customer;
                                      });
                                    }
                                  },
                                  child: Text(
                                    _posText(
                                      context,
                                      'Change',
                                      'تغییر',
                                      'بدلول',
                                    ),
                                  ),
                                ),
                              ],
                            ),
                            const Divider(),
                          ],
                          Text('${s.subtotal}: AFN ${subtotal.compact}'),
                          Text('${s.discount}: − AFN ${discount.compact}'),
                          Text(
                            '${a.posTotal}: AFN ${total.compact}',
                            style: Theme.of(context).textTheme.titleLarge
                                ?.copyWith(fontWeight: FontWeight.w900),
                          ),
                          Text(
                            _posText(
                              context,
                              'Batch allocation is a preview; final stock is checked when saving.',
                              'تخصیص بچ پیش‌نمایش است؛ موجودی هنگام ثبت دوباره بررسی می‌شود.',
                              'د بستې وېش مخکتنه ده؛ د ثبت پر وخت زېرمه بیا کتل کېږي.',
                            ),
                            style: Theme.of(context).textTheme.bodySmall,
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 16),
                    Text(
                      a.posPaymentMethod,
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    Wrap(
                      spacing: 8,
                      runSpacing: 8,
                      children: [
                        for (final item in [
                          (PosTender.cash, a.posCash),
                          (
                            PosTender.bank,
                            _posText(
                              context,
                              'Bank / card',
                              'بانک / کارت',
                              'بانک / کارت',
                            ),
                          ),
                          (PosTender.mobile, a.posMobile),
                          (
                            PosTender.split,
                            _posText(context, 'Split', 'ترکیبی', 'ګډه تادیه'),
                          ),
                        ])
                          ChoiceChip(
                            label: Text(item.$2),
                            selected: tender == item.$1,
                            onSelected: (_) => _select(item.$1),
                          ),
                        ChoiceChip(
                          label: Text(
                            _posText(context, 'Credit', 'قرض', 'پور'),
                          ),
                          selected: tender == PosTender.credit,
                          onSelected:
                              widget.allowCredit && selectedCustomer != null
                              ? (_) => _select(PosTender.credit)
                              : null,
                        ),
                      ],
                    ),
                    Text(
                      _posText(
                        context,
                        'Credit requires a selected customer, synchronized limits and enabled pharmacy policy. Offline credit remains subject to server approval. Bank/card and mobile amounts must already be received.',
                        'قرض نیاز به انتخاب مشتری، سقف اعتبار همگام‌شده و تنظیمات مجاز دارد. قرض آفلاین مشروط به تایید سرور است. پرداخت بانکی/کارت و موبایل باید قبلاً دریافت شده باشد.',
                        'پور ټاکل شوي پېرودونکي، همغږي شوي اعتبار حد او فعاله پالیسۍ ته اړتیا لري. افلاین پور د سرور تایید ته اړتیا لري. بانکي او موبایلي پیسې باید ترلاسه شوې وي.',
                      ),
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                    const SizedBox(height: 12),
                    if (tender == PosTender.cash || tender == PosTender.split)
                      _amountField(
                        cash,
                        _posText(
                          context,
                          'Cash received',
                          'نقد دریافت‌شده',
                          'ترلاسه شوې نغدې',
                        ),
                      ),
                    if (canAdjust)
                      CheckboxListTile(
                        contentPadding: EdgeInsets.zero,
                        title: Text(
                          _posText(
                            context,
                            'Use cash received as adjusted invoice total',
                            'مبلغ نقد دریافتی را مجموع تعدیل‌شده بل قرار دهید',
                            'ترلاسه شوې نغدې د بل سم شوی مجموع وټاکئ',
                          ),
                        ),
                        subtitle: Text('AFN ${originalTotal.compact}'),
                        value: adjustWalkIn,
                        onChanged: (value) => setState(() {
                          adjustWalkIn = value ?? false;
                          error = null;
                        }),
                      ),
                    if (tender == PosTender.bank || tender == PosTender.split)
                      _amountField(bank, a.posBank),
                    if (tender == PosTender.mobile || tender == PosTender.split)
                      _amountField(mobile, a.posMobile),
                    Text(
                      '${a.receiptChange}: ${currentPlan == null ? '—' : 'AFN ${currentPlan.change.compact}'}',
                      style: const TextStyle(fontWeight: FontWeight.w800),
                    ),
                    ...[
                      const SizedBox(height: 12),
                      TextField(
                        key: const ValueKey('pos-prescription-reference'),
                        controller: prescription,
                        maxLength: 120,
                        decoration: InputDecoration(
                          labelText: _posText(
                            context,
                            requiresPrescription ? 'Prescription reference (required)' : 'Prescription reference (if applicable)',
                            requiresPrescription ? 'شماره نسخه (ضروری)' : 'شماره نسخه (در صورت نیاز)',
                            requiresPrescription ? 'د نسخې شمېره (اړینه)' : 'د نسخې شمېره (که اړتیا وي)',
                          ),
                        ),
                      ),
                    ],
                    CheckboxListTile(
                      key: const ValueKey('pos-checkout-print'),
                      contentPadding: EdgeInsets.zero,
                      title: Text(a.receiptPrint),
                      value: print,
                      onChanged: (value) =>
                          setState(() => print = value ?? false),
                    ),
                    CheckboxListTile(
                      contentPadding: EdgeInsets.zero,
                      title: Text(
                        _posText(
                          context,
                          'Share receipt on WhatsApp',
                          'ارسال رسید در واتساپ',
                          'رسید په واټس‌اپ شریکول',
                        ),
                      ),
                      value: share,
                      onChanged: (value) =>
                          setState(() => share = value ?? false),
                    ),
                    if (error != null)
                      Text(
                        error!,
                        style: TextStyle(
                          color: Theme.of(context).colorScheme.error,
                        ),
                      ),
                  ],
                ),
              ),
              Row(
                children: [
                  Expanded(
                    child: OutlinedButton(
                      onPressed: () => Navigator.pop(
                        context,
                        _CheckoutChoice(hold: true, customer: selectedCustomer),
                      ),
                      child: Text(s.hold),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    flex: 2,
                    child: FilledButton(
                      onPressed: () {
                        if (requiresPrescription &&
                            prescription.text.trim().isEmpty) {
                          setState(
                            () => error = _posText(
                              context,
                              'A prescription reference is required for prescription-only medicines.',
                              'برای دواهای نسخه‌ای، شماره نسخه ضروری است.',
                              'د نسخې وړ درملو لپاره د نسخې شمېره اړینه ده.',
                            ),
                          );
                          return;
                        }
                        final payment = plan;
                        if (payment == null) {
                          setState(
                            () => error = _posText(
                              context,
                              'Enter valid payments covering the total; change must be covered by cash.',
                              'مبالغ معتبر وارد کنید؛ باقی پول باید از نقد پرداخت شود.',
                              'سمې پیسې ولیکئ؛ پاتې پیسې باید له نغدو ورکړل شي.',
                            ),
                          );
                          return;
                        }
                        Navigator.pop(
                          context,
                          _CheckoutChoice(
                            plan: payment,
                            walkInTotal: adjustWalkIn
                                ? adjustedTotal?.toString()
                                : null,
                            prescriptionReference: prescription.text.trim(),
                            print: print,
                            share: share,
                            customer: selectedCustomer,
                          ),
                        );
                      },
                      child: Text(a.posCompleteSale),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _CustomerChoice {
  const _CustomerChoice(this.customer);
  final CustomerSnapshot? customer;
}

class _PosCustomerPicker extends StatefulWidget {
  const _PosCustomerPicker({required this.database});
  final PharmacyDatabase database;
  @override
  State<_PosCustomerPicker> createState() => _PosCustomerPickerState();
}

class _PosCustomerPickerState extends State<_PosCustomerPicker> {
  final search = TextEditingController();
  int page = 0;
  late Future<List<CustomerSnapshot>> results;
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    results = OfflineCatalogBrowser(widget.database)
        .customers(search: search.text, page: page);
  }

  @override
  void dispose() {
    search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final a = AppStrings.of(context);
    final s = ModuleStrings.of(context);
    return Scaffold(
      appBar: AppBar(title: Text(a.customers)),
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            children: [
              TextField(
                controller: search,
                decoration: InputDecoration(
                  hintText: a.catalogSearchCustomers,
                  prefixIcon: const Icon(Icons.search),
                ),
                onChanged: (_) => setState(() {
                  page = 0;
                  _load();
                }),
              ),
              ListTile(
                title: Text(a.receiptWalkIn),
                onTap: () =>
                    Navigator.pop(context, const _CustomerChoice(null)),
              ),
              Expanded(
                child: FutureBuilder<List<CustomerSnapshot>>(
                  future: results,
                  builder: (context, snapshot) {
                    if (snapshot.connectionState != ConnectionState.done) {
                      return const Center(child: CircularProgressIndicator());
                    }
                    if (snapshot.hasError) return Text(s.unableToReadCustomers);
                    final customers = snapshot.data ?? [];
                    return ListView(
                      children: [
                        if (customers.isEmpty) Text(s.noCustomersOnDevice),
                        for (final customer in customers)
                          ListTile(
                            title: Text(customer.name),
                            subtitle: Text(customer.phone),
                            onTap: () => Navigator.pop(
                              context,
                              _CustomerChoice(customer),
                            ),
                          ),
                        Row(
                          children: [
                            TextButton(
                              onPressed: page == 0
                                  ? null
                                  : () => setState(() {
                                      page--;
                                      _load();
                                    }),
                              child: Text(s.previousPage),
                            ),
                            TextButton(
                              onPressed: customers.length < 100
                                  ? null
                                  : () => setState(() {
                                      page++;
                                      _load();
                                    }),
                              child: Text(s.nextPage),
                            ),
                          ],
                        ),
                      ],
                    );
                  },
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
