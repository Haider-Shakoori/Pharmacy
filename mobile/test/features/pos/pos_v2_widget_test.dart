import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/features/pos/data/held_sale_repository.dart';
import 'package:businessos_pharmacy/features/pos/presentation/offline_pos_panel.dart';
import 'package:drift/native.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';

Future<void> settleDatabase(WidgetTester tester) async {
  await tester.runAsync(() async {
    for (var i = 0; i < 15; i++) {
      await Future<void>.delayed(const Duration(milliseconds: 10));
      await tester.pump(const Duration(milliseconds: 50));
    }
  });
  await tester.pumpAndSettle();
}

void main() {
  testWidgets(
    'POS checkout route previews FEFO and holds without completing a sale',
    (tester) async {
      final db = PharmacyDatabase(NativeDatabase.memory());
      addTearDown(db.close);
      await tester.runAsync(() async {
        await db.customStatement(
          "INSERT INTO local_medicines (id, brand_name, barcode) VALUES ('m1', 'Test medicine', '12345')",
        );
        await db.customStatement("""
        INSERT INTO local_inventory_batches (id, medicine_id, stock_location_id, batch_number, available_quantity, sale_price, expires_at)
        VALUES ('b1', 'm1', 'main', 'LOT1', '10', '45', 4102444800)
        """);
      });
      final registration = MobileRegistration(
        tenantId: 'tenant-1',
        tenantName: 'Test pharmacy',
        activationId: 'a',
        accessToken: 'test',
        accessExpiresAt: DateTime(2030),
        leaseToken: 'test',
        leaseExpiresAt: DateTime(2030),
        userId: 'cashier',
        userName: 'Cashier',
        userEmail: 'test@example.invalid',
        permissions: ['pos.sell'],
      );
      tester.view.physicalSize = const Size(390, 844);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            mobileRegistrationProvider.overrideWith(
              (ref) async => registration,
            ),
            pharmacyDatabaseProvider.overrideWith((ref) async => db),
          ],
          child: MaterialApp(
            theme: AppTheme.light(),
            localizationsDelegates: darmaltoonLocalizationDelegates,
            supportedLocales: const [Locale('en'), Locale('fa'), Locale('ps')],
            home: const Scaffold(body: SafeArea(child: OfflinePosPanel())),
          ),
        ),
      );
      await settleDatabase(tester);
      expect(find.text('Test medicine'), findsOneWidget);
      await tester.tap(find.byTooltip('Add'));
      await tester.pump();
      expect(find.text('AFN 45'), findsWidgets);
      await tester.tap(find.text('Charge'));
      await settleDatabase(tester);
      expect(find.text('Checkout'), findsOneWidget);
      expect(find.textContaining('FEFO LOT1'), findsOneWidget);
      await tester.ensureVisible(find.text('Split'));
      await tester.tap(find.text('Split'));
      await tester.pumpAndSettle();
      expect(find.text('Cash received'), findsOneWidget);
      expect(find.text('Bank'), findsOneWidget);
      // Do not complete a transaction or invoke hardware.
      await tester.tap(find.text('Hold').last);
      await settleDatabase(tester);
      expect(find.text('New sale'), findsOneWidget);
      final holds = await tester.runAsync(
        () => HeldSaleRepository(db, 'cashier').list(),
      );
      expect(holds, hasLength(1));
      await tester.tap(find.text('Hold 1'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('1 Cart'));
      await settleDatabase(tester);
      expect(find.text('AFN 45'), findsWidgets);
      final remaining = await tester.runAsync(
        () => HeldSaleRepository(db, 'cashier').list(),
      );
      expect(remaining, isEmpty);
      final sales = await tester.runAsync(
        () => db
            .customSelect('SELECT COUNT(*) AS n FROM local_sales')
            .getSingle(),
      );
      expect(sales!.read<int>('n'), 0);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
  for (final locale in [AppLocale.dari, AppLocale.pashto]) {
    testWidgets(
      'registered POS and checkout fit 320px at large text: ${locale.code}',
      (tester) async {
        final db = PharmacyDatabase(NativeDatabase.memory());
        addTearDown(db.close);
        await tester.runAsync(() async {
          await db.customStatement(
            "INSERT INTO local_medicines (id, brand_name, barcode) VALUES ('m1', 'Paracetamol 500 mg', '12345')",
          );
          await db.customStatement("""
          INSERT INTO local_inventory_batches (id, medicine_id, stock_location_id, batch_number, available_quantity, sale_price, expires_at)
          VALUES ('b1', 'm1', 'main', 'LOT1', '10', '45', 4102444800)
          """);
        });
        final registration = MobileRegistration(
          tenantId: 'tenant-1',
          tenantName: 'Test pharmacy',
          activationId: 'a',
          accessToken: 'test',
          accessExpiresAt: DateTime(2030),
          leaseToken: 'test',
          leaseExpiresAt: DateTime(2030),
          userId: 'cashier',
          userName: 'Cashier',
          userEmail: 'test@example.invalid',
          permissions: ['pos.sell'],
        );
        tester.view.physicalSize = const Size(320, 720);
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.resetPhysicalSize);
        addTearDown(tester.view.resetDevicePixelRatio);
        await tester.pumpWidget(
          ProviderScope(
            overrides: [
              mobileRegistrationProvider.overrideWith(
                (ref) async => registration,
              ),
              pharmacyDatabaseProvider.overrideWith((ref) async => db),
            ],
            child: MaterialApp(
              theme: AppTheme.light(),
              locale: locale.locale,
              supportedLocales: const [
                Locale('en'),
                Locale('fa'),
                Locale('ps'),
              ],
              localizationsDelegates: darmaltoonLocalizationDelegates,
              builder: (context, child) => MediaQuery(
                data: MediaQuery.of(context)
                    .copyWith(textScaler: TextScaler.linear(1.7)),
                child: child!,
              ),
              home: const Scaffold(body: SafeArea(child: OfflinePosPanel())),
            ),
          ),
        );
        await settleDatabase(tester);
        expect(tester.takeException(), isNull);
        final add = find.byKey(const ValueKey('pos-add-m1'));
        await tester.scrollUntilVisible(
          add,
          100,
          scrollable: find.byType(Scrollable).first,
        );
        await Scrollable.ensureVisible(tester.element(add), alignment: 0.3);
        await tester.pumpAndSettle();
        expect(add.hitTestable(), findsOneWidget);
        await tester.tap(add);
        await tester.pump();
        final charge = find.text(locale == AppLocale.dari ? 'پرداخت' : 'تادیه');
        await tester.tap(charge);
        await settleDatabase(tester);
        expect(
          find.text(locale == AppLocale.dari ? 'پرداخت فروش' : 'د پلور تادیه'),
          findsOneWidget,
        );
        expect(tester.takeException(), isNull);
        await tester.pumpWidget(const SizedBox.shrink());
      },
    );
  }
}
