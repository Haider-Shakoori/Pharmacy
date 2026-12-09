import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/connected_activation.dart';
import 'package:businessos_pharmacy/core/auth/connected_credentials.dart';
import 'package:businessos_pharmacy/core/auth/connected_reauthentication.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_client.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_localization_delegates.dart';
import 'package:businessos_pharmacy/core/network/connection_profile_repository.dart';
import 'package:businessos_pharmacy/core/network/connection_route_resolver.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/features/pos/data/held_sale_repository.dart';
import 'package:businessos_pharmacy/features/pos/data/offline_pos_checkout_service.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:businessos_pharmacy/features/pos/presentation/offline_pos_panel.dart';
import 'package:businessos_pharmacy/features/receipt/presentation/receipt_print_sheet.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_gate.dart';
import 'package:cryptography/cryptography.dart';
import 'package:drift/native.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

Future<void> settleDatabase(WidgetTester tester) async {
  await tester.runAsync(() async {
    for (var i = 0; i < 15; i++) {
      await Future<void>.delayed(const Duration(milliseconds: 10));
      await tester.pump(const Duration(milliseconds: 50));
    }
  });
  await tester.pumpAndSettle();
}

class _MemorySecureStore implements SecureStore {
  final Map<String, String> values = <String, String>{};

  @override
  Future<void> delete(String key) async {
    values.remove(key);
  }

  @override
  Future<String?> read(String key) async => values[key];

  @override
  Future<void> write(String key, String value) async {
    values[key] = value;
  }
}

Future<MobileRegistration> _registration({
  required DateTime issuedAt,
  required DateTime expiresAt,
  String deviceId = 'device-1',
  String activationId = 'activation-1',
  String tenantId = 'tenant-1',
  String userId = '1',
}) async {
  final Ed25519 algorithm = Ed25519();
  final KeyPair keyPair = await algorithm.newKeyPair();
  final SimplePublicKey publicKey =
      (await keyPair.extractPublicKey()) as SimplePublicKey;
  final Map<String, Object?> payload = <String, Object?>{
    'v': 1,
    'tenant_id': tenantId,
    'subscription_id': 'subscription-1',
    'license_id': 'license-1',
    'license_version': 1,
    'activation_id': activationId,
    'device_id': deviceId,
    'plan_code': 'STANDARD',
    'subscription_status': 'active',
    'issued_at': issuedAt.toUtc().millisecondsSinceEpoch ~/ 1000,
    'expires_at': expiresAt.toUtc().millisecondsSinceEpoch ~/ 1000,
  };
  final String payloadText = jsonEncode(payload);
  final List<int> payloadBytes = utf8.encode(payloadText);
  final Signature signature = await algorithm.sign(
    payloadBytes,
    keyPair: keyPair,
  );

  String urlEncode(List<int> bytes) {
    return base64UrlEncode(bytes).replaceAll('=', '');
  }

  return MobileRegistration(
    tenantId: tenantId,
    tenantName: 'Test Pharmacy',
    activationId: activationId,
    deviceId: deviceId,
    accessToken: 'access',
    accessExpiresAt: expiresAt,
    leaseToken: 'v1.${urlEncode(payloadBytes)}.${urlEncode(signature.bytes)}',
    leaseExpiresAt: expiresAt,
    leasePublicKey: base64Encode(publicKey.bytes),
    userId: userId,
    userName: 'Pharmacist',
    userEmail: 'pharmacist@example.test',
    permissions: const <String>['pos.sell'],
  );
}

void main() {
  test('reauthentication accepts rotated activation and installation, rejects cross-tenant or cross-user response and preserves pending sale', () async {
    final store = _MemorySecureStore(), now = DateTime.now();
    final repo = MobileRegistrationRepository(store);
    final creds = ConnectedCredentials(store, iterations: 1000);
    final service = ConnectedReauthentication(repo, creds);
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final previous = await _registration(
      issuedAt: now,
      expiresAt: now.add(const Duration(days: 2)),
    );
    final fresh = await _registration(
      issuedAt: now,
      expiresAt: now.add(const Duration(days: 2)),
      activationId: 'renewed-activation',
      deviceId: 'new-installation',
    );
    await repo.save(previous);
    await db.customStatement(
      "INSERT INTO local_medicines(prescription_required, id,brand_name) VALUES(0, 'm','Medicine')",
    );
    await db.customStatement(
      "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,sale_price,purchase_cost) VALUES('b','m','main','LOT','10','10','4')",
    );
    await OfflinePosCheckoutService(
      db,
      authorizeTransaction: () async {},
    ).checkout(
      OfflinePosCheckoutRequest(
        stockLocationId: 'main',
        cashierUserId: previous.userId,
        permissions: {'pos.sell'},
        lines: [
          OfflinePosLineInput(medicineId: 'm', quantity: '1', unitPrice: '10'),
        ],
        payments: [OfflinePosPaymentInput(method: 'cash', amount: '10')],
      ),
    );
    final oldQueue =
        (await db.customSelect('SELECT * FROM sync_outbox_entries').getSingle())
            .data;
    for (final wrong in [
      await _registration(
        issuedAt: now,
        expiresAt: now.add(const Duration(days: 2)),
        tenantId: 'other',
        deviceId: 'new-installation',
      ),
      await _registration(
        issuedAt: now,
        expiresAt: now.add(const Duration(days: 2)),
        userId: 'other',
        deviceId: 'new-installation',
      ),
    ]) {
      await expectLater(
        service.replaceAfterServerAuth(
          previous: previous,
          fresh: wrong,
          requestedDeviceId: 'new-installation',
          password: 'test-password',
        ),
        throwsA(isA<MobileRegistrationException>()),
      );
      expect(
        ConnectedCredentials.identity((await repo.load())!),
        ConnectedCredentials.identity(previous),
      );
      expect(await creds.enrolled(wrong), isFalse);
    }
    await expectLater(
      service.replaceAfterServerAuth(
        previous: previous,
        fresh: fresh,
        requestedDeviceId: 'wrong-device',
        password: 'test-password',
      ),
      throwsA(isA<MobileRegistrationException>()),
    );
    await service.replaceAfterServerAuth(
      previous: previous,
      fresh: fresh,
      requestedDeviceId: 'new-installation',
      password: 'test-password',
    );
    expect(
      ConnectedCredentials.identity((await repo.load())!),
      ConnectedCredentials.identity(fresh),
    );
    expect(await creds.unlock(fresh, fresh.userEmail, 'test-password'), isTrue);
    expect(
      (await db.customSelect('SELECT * FROM sync_outbox_entries').getSingle())
          .data,
      oldQueue,
    );
    expect(
      (await db.customSelect('SELECT total FROM local_sales').getSingle())
          .read<String>('total'),
      '10.0000',
    );
  });

  testWidgets(
    'fresh activation shows only license, then persists activation across restart and shows only login',
    (tester) async {
      final store = _MemorySecureStore();
      final locale = ValueNotifier(AppLocale.english);
      addTearDown(locale.dispose);
      final activation = ConnectedActivation(
        tenantId: 'tenant-1',
        tenantName: 'Pharmacy',
        activationId: 'activation-1',
        deviceId: 'device-1',
        proof: 'signed-test-proof',
      );
      var activated = 0;
      final container = ProviderContainer(
        overrides: [
          secureStoreProvider.overrideWithValue(store),
          activateConnectedDeviceProvider.overrideWithValue((license) async {
            expect(license, 'test-license');
            activated++;
            await ConnectedActivationRepository(store).save(activation);
            return activation;
          }),
        ],
      );
      addTearDown(container.dispose);
      Widget app() => UncontrolledProviderScope(
        container: container,
        child: MaterialApp(
          theme: AppTheme.light(),
          localizationsDelegates: darmaltoonLocalizationDelegates,
          supportedLocales: const [Locale('en'), Locale('fa'), Locale('ps')],
          home: StandaloneGate(
            localeNotifier: locale,
            child: const Scaffold(body: Text('Authenticated dashboard')),
          ),
        ),
      );
      await tester.pumpWidget(app());
      await settleDatabase(tester);
      expect(find.byType(TextField), findsOneWidget);
      expect(find.byKey(const ValueKey('activation-license')), findsOneWidget);
      expect(find.byKey(const ValueKey('login-password')), findsNothing);
      await tester.enterText(
        find.byKey(const ValueKey('activation-license')),
        'test-license',
      );
      await tester.tap(find.byKey(const ValueKey('activate-device')));
      await settleDatabase(tester);
      expect(activated, 1);
      expect(find.byKey(const ValueKey('activation-license')), findsNothing);
      expect(find.byType(TextField), findsNWidgets(2));
      expect(find.text('Authenticated dashboard'), findsNothing);
      expect(store.values.values.join(), isNot(contains('test-license')));
      await tester.pumpWidget(const SizedBox.shrink());
      await tester.pumpWidget(app());
      await settleDatabase(tester);
      expect(find.byKey(const ValueKey('login-email')), findsOneWidget);
      expect(find.byKey(const ValueKey('activation-license')), findsNothing);
      expect(activated, 1);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );

  testWidgets(
    'existing installation signs in after server activation changes',
    (tester) async {
      final store = _MemorySecureStore(), now = DateTime.now();
      final repo = MobileRegistrationRepository(store);
      final creds = ConnectedCredentials(store, iterations: 1000);
      final previous = (await tester.runAsync(
        () => _registration(
          issuedAt: now,
          expiresAt: now.add(const Duration(days: 2)),
        ),
      ))!;
      final fresh = (await tester.runAsync(
        () => _registration(
          issuedAt: now,
          expiresAt: now.add(const Duration(days: 2)),
          activationId: 'new-activation',
          deviceId: 'new-device',
        ),
      ))!;
      await tester.runAsync(() => repo.save(previous));
      final locale = ValueNotifier(AppLocale.english);
      addTearDown(locale.dispose);
      final container = ProviderContainer(
        overrides: [
          secureStoreProvider.overrideWithValue(store),
          connectedCredentialsProvider.overrideWithValue(creds),
          connectedOnlineSignInProvider.overrideWithValue(({
            previous,
            activation,
            required email,
            required password,
          }) async {
            expect(activation, isNull);
            expect(email, fresh.userEmail);
            return ConnectedReauthentication(
              repo,
              creds,
            ).replaceAfterServerAuth(
              previous: previous!,
              fresh: fresh,
              requestedDeviceId: 'new-device',
              password: password,
            );
          }),
        ],
      );
      addTearDown(container.dispose);
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: container,
          child: MaterialApp(
            theme: AppTheme.light(),
            localizationsDelegates: darmaltoonLocalizationDelegates,
            supportedLocales: const [Locale('en'), Locale('fa'), Locale('ps')],
            home: StandaloneGate(
              localeNotifier: locale,
              child: const Scaffold(body: Text('Authenticated dashboard')),
            ),
          ),
        ),
      );
      await settleDatabase(tester);
      expect(find.text('License key'), findsNothing);
      expect(find.byType(TextField), findsNWidgets(2));
      await tester.enterText(find.byType(TextField).last, 'test-password');
      await tester.ensureVisible(find.text('Sign in'));
      await tester.tap(find.text('Sign in'));
      await settleDatabase(tester);
      expect(find.text('Authenticated dashboard'), findsOneWidget);
      expect(
        (await tester.runAsync(repo.load))!.activationId,
        'new-activation',
      );
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );

  test('legacy enrolled device pushes a local sale and continues independent streams', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final store = _MemorySecureStore(), now = DateTime.now();
    final user = await _registration(
      issuedAt: now.subtract(const Duration(minutes: 1)),
      expiresAt: now.add(const Duration(days: 2)),
    );
    final registrations = MobileRegistrationRepository(store);
    await registrations.save(user);
    await db.customStatement(
      "INSERT INTO local_medicines(prescription_required, id,brand_name) VALUES(0, 'm','Medicine')",
    );
    await db.customStatement(
      "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,sale_price,purchase_cost) VALUES('b','m','main','LOT','10','10','4')",
    );
    await OfflinePosCheckoutService(
      db,
      authorizeTransaction: () async {},
    ).checkout(
      OfflinePosCheckoutRequest(
        stockLocationId: 'main',
        cashierUserId: user.userId,
        permissions: {'pos.sell'},
        lines: [
          OfflinePosLineInput(medicineId: 'm', quantity: '1', unitPrice: '10'),
        ],
        payments: [OfflinePosPaymentInput(method: 'cash', amount: '10')],
      ),
    );
    var pushes = 0;
    var malformedShift = false;
    final pulled = <String>[];
    final client = MockClient((request) async {
      expect(request.url.host, 'darmaltoon.com');
      expect(request.headers['authorization'], 'Bearer access');
      final path = request.url.path;
      if (path.endsWith('/session/refresh')) {
        return http.Response(
          jsonEncode({
            'data': {
              'access_token': 'access',
              'access_expires_at': user.accessExpiresAt.toIso8601String(),
              'device_id': user.deviceId,
              'offline_lease': {
                'token': user.leaseToken,
                'expires_at': user.leaseExpiresAt.toIso8601String(),
                'public_key': user.leasePublicKey,
              },
            },
          }),
          200,
        );
      }
      if (path.endsWith('/access/branch-scope')) {
        return http.Response(
          jsonEncode({
            'data': {
              'schema_version': 1,
              'tenant_id': user.tenantId,
              'user_id': user.userId,
              'mode': 'assigned',
              'revision': List.filled(64, 'a').join(),
              'enforcement': 'preview_only',
              'offline_authorized': false,
              'permissions': user.permissions,
              'branch_ids': ['branch-a'],
              'location_ids': ['main'],
              'branches': [
                {'id': 'branch-a', 'name': 'A'},
              ],
              'locations': [
                {'id': 'main', 'branch_id': 'branch-a', 'name': 'Stock'},
              ],
            },
          }),
          200,
        );
      }
      if (path.endsWith('/sync/push')) {
        pushes++;
        final event =
            ((jsonDecode(request.body) as Map<String, dynamic>)['events']
                        as List)
                    .single
                as Map<String, dynamic>;
        return http.Response(
          jsonEncode({
            'data': {
              'results': [
                {
                  'idempotency_key': event['idempotency_key'],
                  'status': 'accepted',
                  'server_id': 'sale-server',
                },
              ],
            },
          }),
          200,
        );
      }
      final stream = request.url.pathSegments.last;
      pulled.add(stream);
      if (stream == 'cashier_shifts') {
        if (malformedShift) {
          return http.Response(
            jsonEncode({
              'data': {
                'stream': stream,
                'data': [
                  {'id': 'shift-invalid', 'user_id': true},
                ],
                'next_cursor': 'bad',
                'has_more': false,
              },
            }),
            200,
          );
        }
        return http.Response(
          jsonEncode({'message': 'Unsupported stream'}),
          404,
        );
      }
      return http.Response(
        jsonEncode({
          'data': {
            'stream': stream,
            'data': <Object>[],
            'next_cursor': null,
            'has_more': false,
          },
        }),
        200,
      );
    });
    addTearDown(client.close);
    final gated = MobileSyncEngine(
      registrationRepository: registrations,
      profileRepository: ConnectionProfileRepository(
        store,
        defaultCloudUri: Uri.parse('https://darmaltoon.com'),
      ),
      routeResolver: ConnectionRouteResolver((_) async => true),
      transport: HttpMobileSyncTransport(client),
      repository: MobileSyncRepository(db),
      requireBranchScope: true,
    );
    final before = await MobileSyncRepository(db).pendingOutbox();
    expect(before.length, 1);
    await expectLater(
      gated.syncNow(),
      throwsA(
        predicate<Object>(
          (error) => error.toString().contains('isolated local storage'),
        ),
      ),
    );
    expect(pushes, 0);
    expect(pulled, isEmpty);
    final after = await MobileSyncRepository(db).pendingOutbox();
    expect(after.single.idempotencyKey, before.single.idempotencyKey);
    expect(after.single.payload, before.single.payload);

    final engine = MobileSyncEngine(
      registrationRepository: registrations,
      profileRepository: ConnectionProfileRepository(
        store,
        defaultCloudUri: Uri.parse('https://darmaltoon.com'),
      ),
      routeResolver: ConnectionRouteResolver((_) async => true),
      transport: HttpMobileSyncTransport(client),
      repository: MobileSyncRepository(db),
    );
    await expectLater(
      engine.syncNow(),
      throwsA(
        predicate<Object>(
          (error) => error.toString().contains('cashier_shifts'),
        ),
      ),
    );
    expect(pushes, 1);
    expect(pulled, containsAll(['medicines', 'inventory', 'sales']));
    expect(
      (await db.customSelect('SELECT sync_state FROM local_sales').getSingle())
          .read<String>('sync_state'),
      'synced',
    );
    expect((await MobileSyncRepository(db).status()).pending, 0);
    malformedShift = true;
    pulled.clear();
    await expectLater(
      engine.syncNow(),
      throwsA(
        predicate<Object>(
          (error) => error.toString().contains('cashier_shifts'),
        ),
      ),
    );
    expect(pushes, 1);
    expect(pulled, containsAll(['cashier_shifts', 'sales']));
    expect(await MobileSyncRepository(db).checkpoint('cashier_shifts'), isNull);
  });

  testWidgets(
    'connected login keeps the active screen during registration refresh',
    (tester) async {
      final store = _MemorySecureStore();
      final now = DateTime.now();
      final user = (await tester.runAsync(
        () => _registration(
          issuedAt: now.subtract(const Duration(minutes: 1)),
          expiresAt: now.add(const Duration(days: 2)),
        ),
      ))!;
      final creds = ConnectedCredentials(store, iterations: 1000);
      await tester.runAsync(() async {
        await MobileRegistrationRepository(store).save(user);
        await creds.enrollAfterServerAuth(user, 'test-password');
      });
      final locale = ValueNotifier(AppLocale.english);
      addTearDown(locale.dispose);
      final container = ProviderContainer(
        overrides: [
          secureStoreProvider.overrideWithValue(store),
          connectedCredentialsProvider.overrideWithValue(creds),
        ],
      );
      addTearDown(container.dispose);
      await tester.pumpWidget(
        UncontrolledProviderScope(
          container: container,
          child: MaterialApp(
            theme: AppTheme.light(),
            localizationsDelegates: darmaltoonLocalizationDelegates,
            supportedLocales: const [Locale('en'), Locale('fa'), Locale('ps')],
            home: StandaloneGate(
              localeNotifier: locale,
              child: const Scaffold(body: Text('Authenticated dashboard')),
            ),
          ),
        ),
      );
      await settleDatabase(tester);
      expect(find.text('Sign in'), findsOneWidget);
      expect(find.text('Authenticated dashboard'), findsNothing);
      await tester.enterText(find.byType(TextField).last, 'test-password');
      await tester.tap(find.text('Sign in'));
      await settleDatabase(tester);
      expect(find.text('Authenticated dashboard'), findsOneWidget);
      container.invalidate(mobileRegistrationProvider);
      await tester.pump();
      expect(find.text('Authenticated dashboard'), findsOneWidget);
      await settleDatabase(tester);
      expect(find.text('Authenticated dashboard'), findsOneWidget);
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );

  testWidgets('signed cash checkout persists both sale lines and outbox', (
    tester,
  ) async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final store = _MemorySecureStore();
    final now = DateTime.now();
    final registration = await tester.runAsync(() async {
      final u = await _registration(
        issuedAt: now.subtract(const Duration(minutes: 1)),
        expiresAt: now.add(const Duration(days: 2)),
      );
      await MobileRegistrationRepository(store).save(u);
      await db.customStatement(
        "INSERT INTO local_medicines(prescription_required, id,brand_name) VALUES(0, 'm1','Augmentin'),(0, 'm2','Cefixime')",
      );
      await db.customStatement(
        "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,sale_price,purchase_cost) VALUES('b1','m1','main','LOT1','10','28','15'),('b2','m2','main','LOT2','10','32','20')",
      );
      return u;
    });
    tester.view.physicalSize = const Size(390, 844);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          secureStoreProvider.overrideWithValue(store),
          mobileRegistrationProvider.overrideWith((ref) async => registration),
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
    await tester.enterText(find.byType(TextField).first, 'Augmentin');
    await tester.pump(const Duration(milliseconds: 300));
    await settleDatabase(tester);
    await tester.tap(find.byKey(const ValueKey('pos-add-m1')));
    await tester.pump();
    await tester.enterText(find.byType(TextField).first, 'Cefixime');
    await tester.pump(const Duration(milliseconds: 300));
    await settleDatabase(tester);
    await tester.tap(find.byKey(const ValueKey('pos-add-m2')));
    await tester.pump();
    await tester.tap(find.text('Charge'));
    await settleDatabase(tester);
    expect(find.text('Checkout'), findsOneWidget);
    final scroll = find.descendant(
      of: find.byKey(const ValueKey('pos-checkout-scroll')),
      matching: find.byWidgetPredicate(
        (widget) =>
            widget is Scrollable && widget.axisDirection == AxisDirection.down,
      ),
    );
    expect(scroll, findsOneWidget);
    final printToggle = find.byKey(const ValueKey('pos-checkout-print'));
    await tester.scrollUntilVisible(printToggle, 180, scrollable: scroll);
    await tester.pumpAndSettle();
    expect(tester.widget<CheckboxListTile>(printToggle).value, isTrue);
    await tester.tap(printToggle);
    await tester.pumpAndSettle();
    expect(tester.widget<CheckboxListTile>(printToggle).value, isFalse);
    await tester.tap(find.text('Complete offline sale'));
    await settleDatabase(tester);
    final rows = await tester.runAsync(
      () => db.customSelect('SELECT total,sync_state FROM local_sales').get(),
    );
    expect(rows, hasLength(1));
    expect(rows!.single.read<String>('total'), '60.0000');
    expect(rows.single.read<String>('sync_state'), 'pending');
    final outbox = await tester.runAsync(
      () => db
          .customSelect('SELECT COUNT(*) AS n FROM sync_outbox_entries')
          .getSingle(),
    );
    expect(outbox!.read<int>('n'), 1);
    expect(find.text('Null check operator used on a null value'), findsNothing);
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox.shrink());
  });
  testWidgets(
    'receipt-enabled checkout saves once without automatic printer discovery',
    (tester) async {
      final db = PharmacyDatabase(NativeDatabase.memory());
      addTearDown(db.close);
      final store = _MemorySecureStore();
      final now = DateTime.now();
      final registration = await tester.runAsync(() async {
        final u = await _registration(
          issuedAt: now.subtract(const Duration(minutes: 1)),
          expiresAt: now.add(const Duration(days: 2)),
        );
        await MobileRegistrationRepository(store).save(u);
        await db.customStatement(
          "INSERT INTO local_medicines(prescription_required, id,brand_name) VALUES(0, 'm1','Augmentin'),(0, 'm2','Cefixime')",
        );
        await db.customStatement(
          "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,sale_price,purchase_cost) VALUES('b1','m1','main','LOT1','10','28','15'),('b2','m2','main','LOT2','10','32','20')",
        );
        return u;
      });
      tester.view.physicalSize = const Size(390, 844);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.resetPhysicalSize);
      addTearDown(tester.view.resetDevicePixelRatio);
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            secureStoreProvider.overrideWithValue(store),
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
      await tester.enterText(find.byType(TextField).first, 'Augmentin');
      await tester.pump(const Duration(milliseconds: 300));
      await settleDatabase(tester);
      await tester.tap(find.byKey(const ValueKey('pos-add-m1')));
      await tester.pump();
      await tester.enterText(find.byType(TextField).first, 'Cefixime');
      await tester.pump(const Duration(milliseconds: 300));
      await settleDatabase(tester);
      await tester.tap(find.byKey(const ValueKey('pos-add-m2')));
      await tester.pump();
      await tester.tap(find.text('Charge'));
      await settleDatabase(tester);
      expect(find.text('Checkout'), findsOneWidget);
      final scroll = find.descendant(
        of: find.byKey(const ValueKey('pos-checkout-scroll')),
        matching: find.byWidgetPredicate(
          (widget) =>
              widget is Scrollable &&
              widget.axisDirection == AxisDirection.down,
        ),
      );
      expect(scroll, findsOneWidget);
      final printToggle = find.byKey(const ValueKey('pos-checkout-print'));
      await tester.scrollUntilVisible(printToggle, 180, scrollable: scroll);
      await tester.pumpAndSettle();
      expect(tester.widget<CheckboxListTile>(printToggle).value, isTrue);
      await tester.tap(find.text('Complete offline sale'));
      await settleDatabase(tester);
      expect(find.byType(ReceiptPrintSheet), findsOneWidget);
      expect(tester.takeException(), isNull);
      Navigator.of(tester.element(find.byType(ReceiptPrintSheet))).pop();
      await tester.pumpAndSettle();
      final rows = await tester.runAsync(
        () => db.customSelect('SELECT total,sync_state FROM local_sales').get(),
      );
      expect(rows, hasLength(1));
      expect(rows!.single.read<String>('total'), '60.0000');
      expect(rows.single.read<String>('sync_state'), 'pending');
      final outbox = await tester.runAsync(
        () => db
            .customSelect('SELECT COUNT(*) AS n FROM sync_outbox_entries')
            .getSingle(),
      );
      expect(outbox!.read<int>('n'), 1);
      expect(
        find.text('Null check operator used on a null value'),
        findsNothing,
      );
      expect(tester.takeException(), isNull);
      await tester.pumpWidget(const SizedBox.shrink());
    },
  );
  testWidgets(
    'POS checkout route previews FEFO and holds without completing a sale',
    (tester) async {
      final db = PharmacyDatabase(NativeDatabase.memory());
      addTearDown(db.close);
      await tester.runAsync(() async {
        await db.customStatement(
          "INSERT INTO local_medicines (prescription_required, id, brand_name, barcode) VALUES (0, 'm1', 'Test medicine', '12345')",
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
      // The available-medicine grid is opt-in; legacy search starts empty.
      expect(find.text('Test medicine'), findsNothing);
      await tester.enterText(find.byType(TextField).first, 'Test medicine');
      await tester.pump(const Duration(milliseconds: 300));
      await settleDatabase(tester);
      final add = find.byKey(const ValueKey('pos-add-m1'));
      expect(add, findsOneWidget);
      await tester.tap(add);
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
        final store = _MemorySecureStore();
        addTearDown(db.close);
        await tester.runAsync(() async {
          await db.customStatement(
            "INSERT INTO local_medicines (prescription_required, id, brand_name, barcode) VALUES (0, 'm1', 'Paracetamol 500 mg', '12345')",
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
              secureStoreProvider.overrideWithValue(store),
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
        final search = find.byType(TextField);
        await tester.scrollUntilVisible(
          search,
          100,
          scrollable: find.byType(Scrollable).first,
        );
        await tester.enterText(search.first, 'Paracetamol');
        await tester.pump(const Duration(milliseconds: 300));
        await settleDatabase(tester);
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
