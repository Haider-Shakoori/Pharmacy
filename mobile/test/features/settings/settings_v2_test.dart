import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/localization/locale_preferences.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/settings/data/shift_repository.dart';
import 'package:businessos_pharmacy/features/settings/presentation/connection_mode_card.dart';
import 'package:businessos_pharmacy/features/settings/presentation/device_settings_workspace.dart';
import 'package:drift/native.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

class MemoryStore implements SecureStore {
  final values = <String, String>{};
  @override
  Future<String?> read(String key) async => values[key];
  @override
  Future<void> write(String key, String value) async {
    values[key] = value;
  }

  @override
  Future<void> delete(String key) async {
    values.remove(key);
  }
}

void main() {
  test('language preference survives a new preference instance; unknown values fall back', () async {
    final store = MemoryStore();
    expect(await LocalePreferences(store).load(), AppLocale.english);
    await LocalePreferences(store).save(AppLocale.pashto);
    expect(await LocalePreferences(store).load(), AppLocale.pashto);
    await LocalePreferences(store).save(AppLocale.dari);
    expect(await LocalePreferences(store).load(), AppLocale.dari);
    await store.write(LocalePreferences.key, 'invalid');
    expect(await LocalePreferences(store).load(), AppLocale.english);
  });

  test('shift cache is user scoped, respects incomplete sync and rejects stale reopening', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final sync = MobileSyncRepository(db);
    final repo = ShiftRepository(db);
    Map<String, dynamic> shift(
      String id,
      String user, {
      String status = 'open',
      String stamp = '2026-12-04T00:00:00Z',
    }) => {
      'id': id,
      'user_id': user,
      'stock_location_id': 'main',
      'business_date': '2026-12-04',
      'status': status,
      'opened_at': '2026-12-04T00:00:00Z',
      'is_deleted': false,
      'server_updated_at': stamp,
    };
    Future<void> pull(
      List<Map<String, dynamic>> data, {
      bool more = false,
      String cursor = 'a',
    }) => sync.applyPullPage(
      SyncPullPage(
        stream: 'cashier_shifts',
        data: data,
        nextCursor: cursor,
        hasMore: more,
      ),
    );
    expect((await repo.forUser('u')).complete, isFalse);
    await pull([shift('one', 'u'), shift('two', 'other')], more: true);
    expect((await repo.forUser('u')).complete, isFalse);
    await pull([], cursor: 'b');
    expect((await repo.forUser('u')).complete, isTrue);
    expect((await repo.forUser('u')).open.single.id, 'one');
    await pull([
      shift('one', 'u', status: 'closed', stamp: '2026-12-04T01:00:00Z'),
    ]);
    await pull([shift('one', 'u')]);
    expect((await repo.forUser('u')).open, isEmpty);
    expect((await repo.forUser('other')).open.single.id, 'two');
  });

  testWidgets(
    'registered cloud address is read-only and uses registered tenant',
    (tester) async {
      final store = MemoryStore();
      await tester.pumpWidget(
        MaterialApp(
          home: Scaffold(
            body: SingleChildScrollView(
              child: ConnectionModeCard(
                defaultCloudUri: Uri.parse('https://other.darmaltoon.com'),
                secureStore: store,
                registered: true,
                registeredCloudUrl: 'https://tenant.darmaltoon.com',
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      final fields = find.byType(TextField);
      expect(tester.widget<TextField>(fields.at(1)).readOnly, isTrue);
      expect(
        tester.widget<TextField>(fields.at(1)).controller!.text,
        'https://tenant.darmaltoon.com',
      );
      await tester.ensureVisible(find.byType(FilledButton));
      await tester.tap(find.byType(FilledButton));
      await tester.pumpAndSettle();
      expect(store.values.values.single, contains('tenant.darmaltoon.com'));
    },
  );

  testWidgets('unregistered cloud setting rejects non-Darmaltoon domain', (
    tester,
  ) async {
    final store = MemoryStore();
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: SingleChildScrollView(
            child: ConnectionModeCard(
              defaultCloudUri: Uri.parse('https://tenant.darmaltoon.com'),
              secureStore: store,
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();
    await tester.enterText(
      find.byType(TextField).at(1),
      'https://darmaltoon.com.example.org',
    );
    await tester.ensureVisible(find.byType(FilledButton));
    await tester.tap(find.byType(FilledButton));
    await tester.pumpAndSettle();
    expect(
      find.text('Cloud server must use the Darmaltoon domain.'),
      findsOneWidget,
    );
    expect(store.values, isEmpty);
  });

  for (final locale in [AppLocale.dari, AppLocale.pashto]) {
    testWidgets(
      'language controls fit narrow RTL at large text: ${locale.code}',
      (tester) async {
        final notifier = ValueNotifier(locale);
        addTearDown(notifier.dispose);
        tester.view.physicalSize = const Size(320, 720);
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.resetPhysicalSize);
        addTearDown(tester.view.resetDevicePixelRatio);
        await tester.pumpWidget(
          MaterialApp(
            locale: locale.locale,
            supportedLocales: AppLocale.values.map((l) => l.locale).toList(),
            localizationsDelegates: darmaltoonLocalizationDelegates,
            builder: (context, child) => MediaQuery(
              data: MediaQuery.of(context)
                  .copyWith(textScaler: TextScaler.linear(1.7)),
              child: child!,
            ),
            home: Scaffold(
              body: SingleChildScrollView(
                child: DeviceLanguageCard(notifier: notifier),
              ),
            ),
          ),
        );
        expect(find.byType(ChoiceChip), findsNWidgets(3));
        await tester.tap(find.text('EN'));
        await tester.pumpAndSettle();
        expect(notifier.value, AppLocale.english);
        expect(tester.takeException(), isNull);
      },
    );
  }
}
