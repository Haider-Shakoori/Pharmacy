import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_catalog_workspace.dart';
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
        home: const Scaffold(
          body: SafeArea(
            child: SingleChildScrollView(
              padding: EdgeInsets.all(12),
              child: MedicineCatalogWorkspace(),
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
  testWidgets(
    'catalog browse, barcode search, batch details and duplicate registration guard',
    (tester) async {
      await mountCatalog(tester, AppLocale.english, [
        'pos.sell',
        'medicines.manage',
      ]);
      expect(find.text('2 in local catalog'), findsOneWidget);
      expect(find.text('Panadol'), findsOneWidget);
      await tester.enterText(find.byType(TextField), '12345');
      await tester.pump(const Duration(milliseconds: 300));
      await settle(tester);
      expect(find.text('Panadol'), findsOneWidget);
      expect(find.text('No stock'), findsNothing);
      await tester.ensureVisible(find.text('Panadol'));
      await tester.tap(find.text('Panadol'));
      await tester.pumpAndSettle();
      expect(find.text('LOT1'), findsOneWidget);
      await tester.pageBack();
      await tester.pumpAndSettle();
      final add = find.byTooltip('Add medicine');
      await tester.ensureVisible(add);
      await tester.tap(add);
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField).first, 'Panadol');
      final checkbox = find.byType(CheckboxListTile);
      await tester.ensureVisible(checkbox);
      await tester.tap(checkbox);
      await tester.pumpAndSettle();
      final review = find.text('Use reviewed details');
      await tester.ensureVisible(review);
      await tester.tap(review);
      await settle(tester);
      expect(find.text('Panadol'), findsWidgets);
      final register = find.byType(FilledButton);
      expect(tester.widget<FilledButton>(register).onPressed, isNull);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );

  for (final locale in [AppLocale.dari, AppLocale.pashto]) {
    testWidgets('catalog fits 320px RTL at 170% text: ${locale.code}', (
      tester,
    ) async {
      await mountCatalog(tester, locale, ['pos.sell', 'medicines.manage']);
      expect(find.text('Panadol'), findsOneWidget);
      expect(find.text('No stock'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    });
  }

  testWidgets('read-only cashier cannot register medicine', (tester) async {
    await mountCatalog(tester, AppLocale.english, ['pos.sell']);
    expect(find.byTooltip('Add medicine'), findsNothing);
    expect(find.text('Scan box to add'), findsNothing);
    expect(find.text('Panadol'), findsOneWidget);
    await tester.pumpWidget(const SizedBox.shrink());
  });

  testWidgets('unauthorized user cannot see catalog', (tester) async {
    await mountCatalog(tester, AppLocale.english, []);
    expect(find.text('Panadol'), findsNothing);
    expect(find.byTooltip('Add medicine'), findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
