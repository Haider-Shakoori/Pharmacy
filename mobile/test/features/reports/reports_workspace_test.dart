import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/features/reports/presentation/reports_workspace.dart';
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
    'reports dashboard opens all six reference modules with authorized access',
    (tester) async {
      await mountCatalog(tester, AppLocale.english, [
        'reports.view',
        'inventory.manage',
        'daily_closing.perform',
      ], const ReportsWorkspace());
      expect(find.text('This week'), findsOneWidget);
      expect(find.text('Stock value'), findsOneWidget);
      expect(find.text('Customers owe'), findsOneWidget);
      expect(find.text('Daily closing'), findsOneWidget);
      await tester.ensureVisible(find.text('Customers owe'));
      await tester.tap(find.text('Customers owe'));
      await settle(tester);
      expect(find.text('AFN 12750'), findsWidgets);
      expect(find.text('0–30'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
  testWidgets(
    'reports require permission and closing is separately restricted',
    (tester) async {
      await mountCatalog(tester, AppLocale.english, [
        'reports.view',
      ], const ReportsWorkspace());
      expect(find.text('Daily closing'), findsNothing);
      expect(find.text('Stock value'), findsOneWidget);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
  testWidgets('no report access without reports.view', (tester) async {
    await mountCatalog(tester, AppLocale.english, [
      'pos.sell',
    ], const ReportsWorkspace());
    expect(find.text('Stock value'), findsNothing);
    expect(find.text('This week'), findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
  });
  for (final locale in [AppLocale.dari, AppLocale.pashto]) {
    testWidgets(
      'report directory fits 320px RTL at 170 percent: ${locale.code}',
      (tester) async {
        await mountCatalog(tester, locale, [
          'reports.view',
          'inventory.manage',
          'daily_closing.perform',
        ], const ReportsWorkspace());
        expect(find.byType(ChoiceChip), findsNWidgets(4));
        expect(tester.takeException(), isNull);
        await tester.pumpWidget(const SizedBox.shrink());
      },
    );
  }
}
