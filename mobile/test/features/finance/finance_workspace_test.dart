import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/features/finance/presentation/finance_workspace.dart';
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
      "INSERT INTO local_customers (id,name,phone,balance) VALUES ('c','Test customer','0799123456','999')",
    );
    await db.customStatement(
      "INSERT INTO local_customer_finance (id,credit_limit,email,server_updated_at) VALUES ('c','20000','test@example.invalid',1)",
    );
    await db.customStatement(
      "INSERT INTO local_suppliers (id,name,phone) VALUES ('s','Test supplier','0799123456')",
    );
    await db.customStatement(
      "INSERT INTO local_finance_sales (id,customer_id,number,business_date,status,currency,total,paid,due,line_count,payments_json,is_deleted,server_updated_at) VALUES ('sale','c','S1','2026-11-01','completed','AFN','20000','7250','12750',1,'[]',0,1)",
    );
    await db.customStatement(
      "INSERT INTO local_finance_invoices (id,supplier_id,number,status,currency,total,paid,due,is_deleted,server_updated_at) VALUES ('invoice','s','I1','partially_paid','AFN','1000','500','500',0,1)",
    );
    await db.customStatement(
      "INSERT INTO app_metadata (key,value,updated_at) VALUES ('finance.complete.v1:sales','1',1),('finance.complete.v1:purchase_invoices','1',1),('finance.complete.v1:supplier_payments','1',1)",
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
    cloudBaseUrl: 'https://test.darmaltoon.com',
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
  testWidgets(
    'customer detail shows synced credit and permitted payment and reminder actions',
    (tester) async {
      await mountCatalog(tester, AppLocale.english, [
        'customers.manage',
        'pos.sell',
      ], const FinanceWorkspace(section: FinanceSection.customers));
      await tester.tap(find.text('Test customer'));
      await settle(tester);
      expect(find.text('AFN 12750'), findsOneWidget);
      expect(find.textContaining('Credit limit: AFN 20000'), findsOneWidget);
      expect(find.text('Record payment on web'), findsOneWidget);
      expect(find.text('Statement / print'), findsOneWidget);
      expect(find.text('Remind'), findsOneWidget);
      expect(find.text('AFN 999'), findsNothing);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
  testWidgets(
    'customer read-only POS access does not expose payment/statement actions',
    (tester) async {
      await mountCatalog(tester, AppLocale.english, [
        'pos.sell',
      ], const FinanceWorkspace(section: FinanceSection.customers));
      await tester.tap(find.text('Test customer'));
      await settle(tester);
      expect(find.text('AFN 12750'), findsOneWidget);
      expect(find.text('Record payment on web'), findsNothing);
      expect(find.text('Statement / print'), findsNothing);
      expect(find.text('Remind'), findsNothing);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
  testWidgets(
    'supplier detail shows payable and web form only with proper permissions',
    (tester) async {
      await mountCatalog(tester, AppLocale.english, [
        'purchases.manage',
        'purchases.pay',
      ], const FinanceWorkspace(section: FinanceSection.suppliers));
      await tester.tap(find.text('Test supplier'));
      await settle(tester);
      expect(find.text('AFN 500'), findsWidgets);
      expect(find.text('Record payment on web'), findsOneWidget);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
  testWidgets('finance data is hidden without accounting permission', (
    tester,
  ) async {
    await mountCatalog(tester, AppLocale.english, [
      'pos.sell',
    ], const FinanceWorkspace(section: FinanceSection.overview));
    expect(find.text('AFN 12750'), findsNothing);
    expect(find.text('Open web accounting'), findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
  });
  for (final locale in [AppLocale.dari, AppLocale.pashto]) {
    testWidgets(
      'customer account fits 320px RTL at 170 percent: ${locale.code}',
      (tester) async {
        await mountCatalog(tester, locale, [
          'customers.manage',
          'pos.sell',
        ], const FinanceWorkspace(section: FinanceSection.customers));
        await tester.tap(find.text('Test customer'));
        await settle(tester);
        expect(find.text('AFN 12750'), findsOneWidget);
        expect(tester.takeException(), isNull);
        await tester.pumpWidget(const SizedBox.shrink());
      },
    );
    testWidgets('finance overview fits narrow RTL: ${locale.code}', (
      tester,
    ) async {
      await mountCatalog(tester, locale, [
        'accounting.manage',
      ], const FinanceWorkspace(section: FinanceSection.overview));
      expect(find.text('AFN 12750'), findsOneWidget);
      expect(find.text('AFN 500'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    });
  }
}
