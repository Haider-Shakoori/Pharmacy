import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/features/catalog/presentation/stock_workspace.dart';
import 'package:businessos_pharmacy/features/purchasing/presentation/goods_receipt_worksheet.dart';
import 'package:businessos_pharmacy/features/purchasing/presentation/offline_purchasing_panel.dart';
import 'package:drift/native.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

Future<void> settle(WidgetTester tester) async {
  await tester.runAsync(() async {
    for (var i = 0; i < 15; i++) {
      await Future<void>.delayed(const Duration(milliseconds: 10));
      await tester.pump(const Duration(milliseconds: 50));
    }
  });
  await tester.pumpAndSettle();
}

Future<PharmacyDatabase> mountCatalog(
  WidgetTester tester,
  AppLocale locale,
  List<String> permissions,
  Widget screen,
) async {
  final db = PharmacyDatabase(NativeDatabase.memory());
  addTearDown(db.close);
  await tester.runAsync(() async {
    await db.customStatement(
      "INSERT INTO local_medicines (id, brand_name, barcode, generic_name, strength) VALUES ('m1','Panadol','12345','Paracetamol','500mg'), ('m2','No stock',NULL,NULL,NULL)",
    );
    await db.customStatement("""
      INSERT INTO local_inventory_batches (id, medicine_id, stock_location_id, batch_number, available_quantity, sale_price, expires_at)
      VALUES ('b1', 'm1', 'main', 'LOT1', '10', '45', 4102444800)
      """);
    await db.customStatement(
      "INSERT INTO local_stock_locations (id,branch_id,code,name,is_active,is_deleted,server_updated_at) VALUES ('main','branch','M','Main store',1,0,1)",
    );
    await db.customStatement(
      "INSERT INTO local_inventory_batches (id,medicine_id,stock_location_id,batch_number,available_quantity,purchase_cost,expires_at) VALUES ('expired','m1','main','OLD','3','10',1)",
    );
    await db.customStatement(
      "INSERT INTO local_suppliers (id,name) VALUES ('supplier','Test supplier')",
    );
    await db.customStatement(
      "INSERT INTO local_purchase_orders (id,supplier_id,number,status,currency,grand_total,lines_json) VALUES ('order','supplier','PO-001','approved','AFN','100','[]')",
    );
  });
  final user = MobileRegistration(
    tenantId: 'tenant',
    tenantName: 'Test pharmacy',
    activationId: 'a',
    accessToken: 'test',
    accessExpiresAt: DateTime(2030),
    leaseToken: 'test',
    leaseExpiresAt: DateTime(2030),
    userId: 'pharmacist',
    userName: 'Test',
    userEmail: 'test@example.invalid',
    permissions: permissions,
  );
  tester.view.physicalSize = const Size(320, 760);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        mobileRegistrationProvider.overrideWith((ref) async => user),
        pharmacyDatabaseProvider.overrideWith((ref) async => db),
      ],
      child: MaterialApp(
        locale: locale.locale,
        supportedLocales: AppLocale.values.map((l) => l.locale).toList(),
        localizationsDelegates: darmaltoonLocalizationDelegates,
        theme: AppTheme.light(),
        builder: (context, child) => MediaQuery(
          data: MediaQuery.of(context)
              .copyWith(textScaler: TextScaler.linear(locale.isRtl ? 1.7 : 1)),
          child: Directionality(
            textDirection: locale.isRtl ? TextDirection.rtl : TextDirection.ltr,
            child: child!,
          ),
        ),
        home: Scaffold(
          body: SafeArea(
            child: SingleChildScrollView(
              padding: const EdgeInsets.all(12),
              child: screen,
            ),
          ),
        ),
      ),
    ),
  );
  await settle(tester);
  return db;
}

void main() {
  testWidgets('inventory expiry shows real expired cost and storage name', (
    tester,
  ) async {
    await mountCatalog(tester, AppLocale.english, [
      'inventory.manage',
    ], const StockWorkspace());
    await tester.tap(find.widgetWithText(ChoiceChip, 'Expiry'));
    await settle(tester);
    expect(find.text('Expired — remove from sale'), findsOneWidget);
    expect(find.text('AFN 30'), findsWidgets);
    await tester.tap(find.widgetWithText(ChoiceChip, 'Storage'));
    await settle(tester);
    expect(find.text('Main store'), findsOneWidget);
    await tester.tap(find.widgetWithText(ChoiceChip, 'Movements'));
    await settle(tester);
    expect(find.text('No local sale movements'), findsOneWidget);
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox.shrink());
  });
  testWidgets('cashier cannot see acquisition value in inventory', (
    tester,
  ) async {
    await mountCatalog(tester, AppLocale.english, [
      'pos.sell',
    ], const StockWorkspace());
    await tester.tap(find.widgetWithText(ChoiceChip, 'Expiry'));
    await settle(tester);
    expect(find.text('AFN 30'), findsNothing);
    expect(find.text('Expired — remove from sale'), findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });
  for (final locale in [AppLocale.dari, AppLocale.pashto]) {
    testWidgets('inventory and purchasing fit narrow RTL: ${locale.code}', (
      tester,
    ) async {
      await mountCatalog(tester, locale, [
        'inventory.manage',
      ], const StockWorkspace());
      expect(find.text('Panadol'), findsOneWidget);
      final chips = find.byType(ChoiceChip);
      await tester.tap(chips.at(2));
      await settle(tester);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    });
    testWidgets('purchasing fits narrow RTL: ${locale.code}', (tester) async {
      await mountCatalog(tester, locale, [
        'purchases.manage',
      ], const OfflinePurchasingPanel());
      expect(find.text('PO-001'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    });
  }
  testWidgets('receiving worksheet requires authorizer and preserves stock', (
    tester,
  ) async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    int calls = 0;
    await tester.pumpWidget(
      MaterialApp(
        home: GoodsReceiptWorksheet(
          database: db,
          purchaseOrderId: 'order',
          orderNumber: 'PO-1',
          orderStatus: 'approved',
          lines: [
            {
              'id': 'line',
              'description': 'Medicine',
              'ordered_quantity': '10',
              'received_quantity': '0',
              'unit_cost': '10',
            },
          ],
          authorize: () async {
            calls++;
            throw StateError('License blocked');
          },
        ),
      ),
    );
    await settle(tester);
    await tester.enterText(find.byType(TextField).first, '2');
    await tester.tap(find.text('Queue goods receipt'));
    await settle(tester);
    expect(calls, 1);
    expect(find.textContaining('License blocked'), findsWidgets);
    final row = await tester.runAsync(
      () => db
          .customSelect('SELECT COUNT(*) AS n FROM sync_outbox_entries')
          .getSingle(),
    );
    expect(row!.read<int>('n'), 0);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
