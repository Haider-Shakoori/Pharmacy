import 'dart:convert';

import 'package:businessos_pharmacy/app/app.dart';
import 'package:businessos_pharmacy/core/auth/connected_activation.dart';
import 'package:businessos_pharmacy/core/auth/connected_credentials.dart';
import 'package:businessos_pharmacy/core/auth/connected_reauthentication.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/network/connectivity_monitor.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:integration_test/integration_test.dart';
import 'package:uuid/uuid.dart';

/// Use the real platform Keychain/Keystore, but with unique test-only keys.
/// No real tenant credentials, network writes, or existing records are used.
class _TestStore implements SecureStore {
  _TestStore(this.prefix);
  final String prefix;
  final SecureStore native = EncryptedSecureStore();
  final keys = <String>{};

  @override
  Future<String?> read(String key) => native.read('$prefix.$key');
  @override
  Future<void> write(String key, String value) async {
    keys.add(key);
    await native.write('$prefix.$key', value);
  }

  @override
  Future<void> delete(String key) => native.delete('$prefix.$key');

  Future<void> clean() async {
    for (final key in keys) {
      await delete(key);
    }
  }
}

/// Prevent any request to the live server with our synthetic credentials.
class _OfflineMonitor implements ConnectivityMonitor {
  @override
  Future<NetworkLinkState> current() async => NetworkLinkState.offline;
  @override
  Stream<NetworkLinkState> watch() => Stream.value(NetworkLinkState.offline);
}

Future<MobileRegistration> _registration(
  String id, {
  String activationId = 'test-activation',
  String deviceId = 'test-device',
}) async {
  final now = DateTime.now().toUtc();
  final expiry = now.add(const Duration(days: 2));
  final algorithm = Ed25519();
  final pair = await algorithm.newKeyPair();
  final public = await pair.extractPublicKey();
  final bytes = utf8.encode(
    jsonEncode({
      'v': 1,
      'tenant_id': id,
      'activation_id': activationId,
      'device_id': deviceId,
      'subscription_status': 'active',
      'issued_at':
          now.subtract(const Duration(minutes: 1)).millisecondsSinceEpoch ~/
          1000,
      'expires_at': expiry.millisecondsSinceEpoch ~/ 1000,
    }),
  );
  final signature = await algorithm.sign(bytes, keyPair: pair);
  return MobileRegistration(
    tenantId: id,
    tenantName: 'Runtime QA Pharmacy',
    activationId: activationId,
    deviceId: deviceId,
    accessToken: 'test-only-not-valid-on-server',
    accessExpiresAt: expiry,
    leaseToken:
        'v1.${base64UrlEncode(bytes)}.${base64UrlEncode(signature.bytes)}',
    leaseExpiresAt: expiry,
    leasePublicKey: base64Encode(public.bytes),
    userId: 'cashier',
    userName: 'QA Cashier',
    userEmail: 'qa@example.invalid',
    permissions: ['pos.sell'],
    cloudBaseUrl: 'https://darmaltoon.com',
  );
}

Future<void> _waitFor(
  WidgetTester tester,
  Finder finder, {
  Duration timeout = const Duration(seconds: 90),
}) async {
  final deadline = DateTime.now().add(timeout);
  while (finder.evaluate().isEmpty && DateTime.now().isBefore(deadline)) {
    await tester.pump(const Duration(milliseconds: 200));
    await Future<void>.delayed(const Duration(milliseconds: 100));
  }
  expect(finder, findsWidgets);
}

Future<void> _tapVisible(WidgetTester tester, Finder finder) async {
  await _waitFor(tester, finder);
  await tester.ensureVisible(finder);
  await tester.pumpAndSettle();
  expect(finder.hitTestable(), findsOneWidget);
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

void main() {
  IntegrationTestWidgetsFlutterBinding.ensureInitialized();

  testWidgets('native startup, login, refresh, checkout and durable restart', (
    tester,
  ) async {
    final id = 'runtime-qa-${const Uuid().v4()}';
    final store = _TestStore(id);
    addTearDown(store.clean);
    // Exercise actual connectivity platform plugin; test app itself is offline.
    await ConnectivityPlusMonitor().current();
    final user = await _registration(id);
    final renewed = await _registration(
      id,
      activationId: "renewed-activation",
      deviceId: "renewed-device",
    );
    final repo = ProviderContainer(
      overrides: [
        secureStoreProvider.overrideWithValue(store),
        connectivityMonitorProvider.overrideWithValue(_OfflineMonitor()),
        activateConnectedDeviceProvider.overrideWithValue((key) async {
          expect(key, 'qa-license');
          final activation = ConnectedActivation(
            tenantId: id,
            tenantName: user.tenantName,
            activationId: user.activationId,
            deviceId: user.deviceId!,
            proof: user.leaseToken,
          );
          await ConnectedActivationRepository(store).save(activation);
          return activation;
        }),
        connectedOnlineSignInProvider.overrideWithValue(({
          previous,
          activation,
          required email,
          required password,
        }) async {
          expect(email, user.userEmail);
          if (previous == null) {
            expect(activation?.activationId, user.activationId);
            await ConnectedCredentials(store)
                .enrollAfterServerAuth(user, password);
            await MobileRegistrationRepository(store).save(user);
            await ConnectedActivationRepository(store).clear();
            return user;
          }
          expect(activation, isNull);
          return ConnectedReauthentication(
            MobileRegistrationRepository(store),
            ConnectedCredentials(store),
          ).replaceAfterServerAuth(
            previous: previous,
            fresh: renewed,
            requestedDeviceId: renewed.deviceId!,
            password: password,
          );
        }),
      ],
    );
    addTearDown(repo.dispose);
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: repo,
        child: const BusinessOsPharmacyApp(),
      ),
    );
    await _waitFor(tester, find.byKey(const ValueKey('activate-device')));
    expect(find.byType(TextField), findsOneWidget);
    expect(find.byKey(const ValueKey('login-password')), findsNothing);
    await tester.enterText(
      find.byKey(const ValueKey('activation-license')),
      'qa-license',
    );
    await _tapVisible(tester, find.byKey(const ValueKey('activate-device')));
    await _waitFor(tester, find.byKey(const ValueKey('login-password')));
    expect(find.byKey(const ValueKey('activation-license')), findsNothing);
    await tester.pumpWidget(const SizedBox.shrink());
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: repo,
        child: const BusinessOsPharmacyApp(),
      ),
    );
    await _waitFor(tester, find.byKey(const ValueKey('login-password')));
    expect(find.byKey(const ValueKey('activation-license')), findsNothing);
    expect(find.byType(NavigationBar), findsNothing);
    final registrationRepo = repo.read(mobileRegistrationRepositoryProvider);
    await tester.enterText(
      find.byKey(const ValueKey('login-email')),
      user.userEmail,
    );
    await tester.enterText(
      find.byKey(const ValueKey('login-password')),
      'qa-password-123',
    );
    await _tapVisible(tester, find.byKey(const ValueKey('login-submit')));
    await _waitFor(tester, find.byType(NavigationBar));
    expect((await registrationRepo.load())?.activationId, user.activationId);
    expect(await ConnectedActivationRepository(store).load(), isNull);
    final db = await repo.read(pharmacyDatabaseProvider.future);
    await db.customStatement(
      "INSERT INTO local_medicines(prescription_required, id,brand_name) VALUES(0, 'm1','QA Medicine A'),(0, 'm2','QA Medicine B')",
    );
    await db.customStatement(
      "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,sale_price,purchase_cost) VALUES('b1','m1','main','LOT1','10','28','15'),('b2','m2','main','LOT2','10','32','20')",
    );
    await _tapVisible(tester, find.text('POS'));
    await _waitFor(tester, find.byKey(const ValueKey('pos-add-m1')));
    await _tapVisible(tester, find.byKey(const ValueKey('pos-add-m1')));
    await _tapVisible(tester, find.byKey(const ValueKey('pos-add-m2')));
    expect(find.text('AFN 60'), findsWidgets);

    // Real registration invalidation must preserve the POS tab and cart.
    repo.invalidate(mobileRegistrationProvider);
    await tester.pump();
    await _waitFor(tester, find.text('Charge'));
    expect(find.text('AFN 60'), findsWidgets);
    expect(
      identical(await repo.read(pharmacyDatabaseProvider.future), db),
      isTrue,
    );
    await _tapVisible(tester, find.text('Charge'));
    await _waitFor(tester, find.byKey(const ValueKey('pos-checkout-scroll')));
    // Match the actual vertical checkout ListView, not a text field's
    // horizontal EditableText scrollable. Wait for the route transition.
    await tester.pumpAndSettle();
    final checkoutScroll = find.descendant(
      of: find.byKey(const ValueKey('pos-checkout-scroll')),
      matching: find.byWidgetPredicate(
        (widget) =>
            widget is Scrollable && widget.axisDirection == AxisDirection.down,
      ),
    );
    expect(checkoutScroll, findsOneWidget);
    final printToggle = find.byKey(const ValueKey('pos-checkout-print'));
    await tester.scrollUntilVisible(
      printToggle,
      180,
      scrollable: checkoutScroll,
      maxScrolls: 30,
    );
    await tester.pumpAndSettle();
    expect(tester.widget<CheckboxListTile>(printToggle).value, isTrue);
    await _tapVisible(tester, printToggle);
    expect(tester.widget<CheckboxListTile>(printToggle).value, isFalse);
    await _tapVisible(tester, find.text('Complete offline sale'));
    await _waitFor(tester, find.text('Charge'));
    final deadline = DateTime.now().add(const Duration(seconds: 30));
    while ((await db
                    .customSelect('SELECT COUNT(*) AS n FROM local_sales')
                    .getSingle())
                .read<int>('n') ==
            0 &&
        DateTime.now().isBefore(deadline)) {
      await tester.pump(const Duration(milliseconds: 200));
      await Future<void>.delayed(const Duration(milliseconds: 100));
    }
    final sale = await db
        .customSelect('SELECT total,sync_state FROM local_sales')
        .getSingle();
    expect(sale.read<String>('total'), '60.0000');
    expect(sale.read<String>('sync_state'), 'pending');
    expect(
      (await db
              .customSelect('SELECT COUNT(*) AS n FROM sync_outbox_entries')
              .getSingle())
          .read<int>('n'),
      1,
    );
    expect(
      (await db
              .customSelect('SELECT COUNT(*) AS n FROM local_sale_lines')
              .getSingle())
          .read<int>('n'),
      2,
    );
    final stock = await db
        .customSelect(
          'SELECT available_quantity FROM local_inventory_batches ORDER BY id',
        )
        .get();
    expect(stock.map((r) => r.read<String>('available_quantity')), [
      '9.0000',
      '9.0000',
    ]);
    expect(find.text('Null check operator used on a null value'), findsNothing);
    expect(tester.takeException(), isNull);

    // Open a second connection to the actual persistent database, not memory.
    final reopened = PharmacyDatabase.forScope(
      LocalDatabaseScope.forTenant(id),
    );
    try {
      expect(
        (await reopened
                .customSelect('SELECT total FROM local_sales')
                .getSingle())
            .read<String>('total'),
        '60.0000',
      );
      expect(
        (await reopened
                .customSelect('SELECT COUNT(*) AS n FROM sync_outbox_entries')
                .getSingle())
            .read<int>('n'),
        1,
      );
    } finally {
      await reopened.close();
    }
    await tester.pumpWidget(const SizedBox.shrink());
    await tester.pump();
    // New application instance must require login again without clearing data.
    await tester.pumpWidget(
      UncontrolledProviderScope(
        container: repo,
        child: const BusinessOsPharmacyApp(),
      ),
    );
    await _waitFor(tester, find.text('Sign in'));
    expect(find.byType(NavigationBar), findsNothing);
    expect(tester.takeException(), isNull);
    // A renewed server activation must retain the original tenant database
    // and every pending sale, even when the installation binding changes.
    await _tapVisible(tester, find.text('Verify changed password online'));
    expect(find.byKey(const ValueKey('activation-license')), findsNothing);
    expect(find.byType(TextField), findsNWidgets(2));
    await tester.enterText(find.byType(TextField).last, 'qa-password-123');
    await _tapVisible(tester, find.text('Sign in'));
    await _waitFor(tester, find.byType(NavigationBar));
    expect((await registrationRepo.load())?.activationId, renewed.activationId);
    expect(
      identical(await repo.read(pharmacyDatabaseProvider.future), db),
      isTrue,
    );
    expect(
      (await db.customSelect('SELECT total FROM local_sales').getSingle())
          .read<String>('total'),
      '60.0000',
    );
    expect(
      (await db
              .customSelect('SELECT COUNT(*) AS n FROM sync_outbox_entries')
              .getSingle())
          .read<int>('n'),
      1,
    );
    expect(tester.takeException(), isNull);
    await tester.pumpWidget(const SizedBox.shrink());
  });
}
