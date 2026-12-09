import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/network/online_checkout_recovery.dart';
import 'package:businessos_pharmacy/core/network/online_mobile_client.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

class _MemoryStore implements SecureStore {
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
  test(
    'signed hybrid registration is accepted; mismatched modes are denied',
    () async {
      final algorithm = Ed25519();
      final authority = await algorithm.newKeyPairFromSeed(List.filled(32, 7));
      final seed = List<int>.filled(32, 3);
      final device = await algorithm.newKeyPairFromSeed(seed);
      String hex(List<int> bytes) =>
          bytes.map((b) => b.toRadixString(16).padLeft(2, '0')).join();
      final fingerprint = hex(
        (await Sha256().hash([
          ...utf8.encode('ed25519'),
          0,
          ...(await device.extractPublicKey()).bytes,
        ])).bytes,
      );
      final store = _MemoryStore();
      await store.write('installation_id', 'device-1');
      await store.write(
        'darmaltoon.released-mobile.key.v2.device-1',
        base64Encode(seed),
      );
      final protocol = ReleasedMobileProtocol(
        store: store,
        publicKey: base64Encode((await authority.extractPublicKey()).bytes),
        platform: 'ios',
        useNativeKey: false,
      );
      String encode(List<int> bytes) =>
          base64UrlEncode(bytes).replaceAll('=', '');
      Future<String> sign(Map<String, Object?> claims) async {
        final bytes = utf8.encode(jsonEncode(claims));
        final signature = await algorithm.sign(bytes, keyPair: authority);
        return 'v1.${encode(bytes)}.${encode(signature.bytes)}';
      }

      final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;
      DateTime at(int epoch) =>
          DateTime.fromMillisecondsSinceEpoch(epoch * 1000, isUtc: true);

      Future<MobileRegistration> registration({
        String mode = 'hybrid',
        String? offlineMode,
        bool omitLease = false,
        bool onlinePurpose = false,
      }) async {
        final policy = <String, Object?>{
          'schema_version': 2,
          'entitlement_version': 7,
          'edition': 'all_in_one',
          'web': true,
          'desktop': true,
          'mobile': true,
          'desktop_cloud_sync': true,
          'max_active_users': 5,
          'max_branches': 2,
          'max_windows_devices': 1,
          'max_lan_terminals': 0,
          'max_android_devices': 1,
          'max_ios_devices': 1,
          'offline_verification_seconds': 86400,
          'features': <String>[],
          'desktop_mode': 'hybrid',
          'mobile_mode': mode,
        };
        final common = <String, Object?>{
          'v': 1,
          'tenant_id': 'tenant-1',
          'license_id': 'license-1',
          'subscription_id': 'subscription-1',
          'activation_id': 'activation-1',
          'device_id': 'device-1',
          'platform': 'ios',
          'device_key_fingerprint': fingerprint,
          'license_version': 1,
          'entitlement_version': 7,
          'policy_schema_version': 2,
          'native_mode': mode,
          'issued_at': now,
        };
        final access = <String, Object?>{
          ...common,
          'purpose': onlinePurpose
              ? 'released_mobile_online_access'
              : 'released_mobile_access',
          'native_policy': policy,
          'user_id': 1,
          'session_version': 1,
          'permissions': ['pos.sell'],
          'expires_at': now + 900,
        };
        final lease = await sign({
          ...common,
          'purpose': 'license_entitlements',
          'native_mode': offlineMode ?? mode,
          'policy': policy,
          'subscription_status': 'active',
          'subscription_expires_at': now + 86400,
          'expires_at': now + 3600,
        });
        final session = await sign({
          ...access,
          'purpose': 'released_mobile_offline_session',
          'entitlement_sha256': hex(
            (await Sha256().hash(utf8.encode(lease))).bytes,
          ),
          'expires_at': now + 3600,
        });
        return MobileRegistration(
          tenantId: 'tenant-1',
          tenantName: 'Test Pharmacy',
          activationId: 'activation-1',
          deviceId: 'device-1',
          accessToken: await sign(access),
          accessExpiresAt: at(now + 900),
          leaseToken: omitLease ? '' : lease,
          leaseExpiresAt: at(now + 3600),
          offlineSessionToken: omitLease ? null : session,
          releasedProtocol: true,
          userId: '1',
          userName: 'Test user',
          userEmail: 'test@example.invalid',
          permissions: const ['pos.sell'],
        );
      }

      final valid = await registration();
      final verified = await protocol.verifyRegistration(
        valid,
        requireOffline: true,
      );
      expect(verified['native_mode'], 'hybrid');
      final online = await registration(
        mode: 'online_only',
        onlinePurpose: true,
        omitLease: true,
      );
      expect(
        (await protocol.verifyOnlineRegistration(online))['native_mode'],
        'online_only',
      );
      await expectLater(
        protocol.verifyRegistration(online, requireOffline: false),
        throwsFormatException,
      );
      await expectLater(
        protocol.verifyOnlineRegistration(valid),
        throwsFormatException,
      );
      await expectLater(
        protocol.verifyOnlineRegistration(
          await registration(mode: 'online_only', onlinePurpose: true),
        ),
        throwsFormatException,
      );

      const revision =
          'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
      final input = <String, Object?>{
        'branch_id': 'branch-1',
        'stock_location_id': 'location-1',
        'idempotency_key': 'f8cd9217-04b7-456b-a5f4-999ceee169c0',
      };
      final intent = OnlineCheckoutIntent(input);
      input['branch_id'] = 'changed';
      var attempts = 0;
      final client = OnlineMobileClient(
        registration: online,
        protocol: protocol,
        client: MockClient((request) async {
          attempts++;
          expect(request.url.host, 'darmaltoon.com');
          expect(request.url.path, '/api/v2/mobile/online/pos/checkout');
          expect(request.method, 'POST');
          expect(request.body, intent.body);
          expect((jsonDecode(request.body) as Map<String, dynamic>)['branch_id'], 'branch-1');
          expect(request.followRedirects, isFalse);
          return http.Response(
            jsonEncode({
              'data': {
                'status': 'accepted',
                'idempotency_key': intent.key,
                'receipt': {
                  'tenant_id': online.tenantId,
                  'user_id': online.userId,
                  'branch_id': intent.branchId,
                  'stock_location_id': intent.locationId,
                  'scope_revision': revision,
                  'sale_id': 'server-sale-1',
                  'currency': 'AFN',
                  'idempotency_key': 'online_mobile_checkout_v1:${intent.key}',
                },
              },
            }),
            200,
          );
        }),
      );
      expect(
        (await client.checkout(intent, revision))['sale_id'],
        'server-sale-1',
      );
      expect(attempts, 1);
      expect(await protocol.isOnlineOnlyCredential(online), isTrue);
      expect(await protocol.isOnlineOnlyCredential(valid), isFalse);

      var lostAttempts = 0;
      final lost = OnlineMobileClient(
        registration: online,
        protocol: protocol,
        client: MockClient((request) async {
          lostAttempts++;
          expect(request.body, intent.body);
          // The request must already be durable before it reaches the server.
          expect(
            await store.read(OnlineCheckoutRecovery.storageKey),
            isNotNull,
          );
          throw http.ClientException('simulated lost response');
        }),
      );
      final recovery = OnlineCheckoutRecovery(store, online);
      await expectLater(
        recovery.submit(lost, intent, revision),
        throwsA(isA<http.ClientException>()),
      );
      expect(lostAttempts, 1);
      final restarted = OnlineCheckoutRecovery(store, online);
      expect((await restarted.load())!.body, intent.body);
      await expectLater(
        restarted.submit(
          client,
          OnlineCheckoutIntent({
            ...input,
            'idempotency_key': '22222222-2222-4222-8222-222222222222',
          }),
          revision,
        ),
        throwsFormatException,
      );
      expect(attempts, 1);
      expect(
        (await restarted.submit(client, intent, revision))['sale_id'],
        'server-sale-1',
      );
      expect(attempts, 2);
      expect((await restarted.load())!.key, intent.key);
      final status = OnlineMobileClient(
        registration: online,
        protocol: protocol,
        client: MockClient((request) async {
          expect(request.method, 'GET');
          expect(request.url.path, '/api/v2/mobile/online/pos/recover');
          return http.Response(
            jsonEncode({
              'data': {
                'status': 'accepted',
                'idempotency_key': intent.key,
                'receipt': {
                  'tenant_id': online.tenantId,
                  'user_id': online.userId,
                  'branch_id': intent.branchId,
                  'stock_location_id': intent.locationId,
                  'scope_revision': revision,
                  'sale_id': 'server-sale-1',
                  'currency': 'AFN',
                  'idempotency_key': 'online_mobile_checkout_v1:${intent.key}',
                },
              },
            }),
            200,
          );
        }),
      );
      await expectLater(
        restarted.acknowledge(status, revision, 'wrong-sale'),
        throwsFormatException,
      );
      expect(await restarted.load(), isNotNull);
      await restarted.acknowledge(status, revision, 'server-sale-1');
      expect(await restarted.load(), isNull);

      await expectLater(
        restarted.submit(lost, intent, revision),
        throwsA(isA<http.ClientException>()),
      );
      var cancelledOnServer = false;
      final cancellationClient = OnlineMobileClient(
        registration: online,
        protocol: protocol,
        client: MockClient((request) async {
          if (request.method == 'POST') {
            expect(request.url.path, '/api/v2/mobile/online/pos/cancel');
            expect((jsonDecode(request.body) as Map<String, dynamic>)['idempotency_key'], intent.key);
            cancelledOnServer = true;
            // Server committed cancellation, but the response was lost.
            throw http.ClientException('simulated lost cancellation response');
          }
          expect(request.url.path, '/api/v2/mobile/online/pos/recover');
          return http.Response(
            jsonEncode({
              'data': {
                'status': cancelledOnServer ? 'cancelled' : 'unconfirmed',
                'idempotency_key': intent.key,
                'tenant_id': online.tenantId,
                'user_id': online.userId,
                'activation_id': online.activationId,
                'branch_id': intent.branchId,
                'stock_location_id': intent.locationId,
                'scope_revision': revision,
              },
            }),
            200,
          );
        }),
      );
      await expectLater(
        restarted.acknowledgeCancellation(cancellationClient, revision),
        throwsFormatException,
      );
      await expectLater(
        restarted.cancel(cancellationClient, revision),
        throwsA(isA<http.ClientException>()),
      );
      expect(await restarted.load(), isNotNull);
      final afterRestart = OnlineCheckoutRecovery(store, online);
      expect(
        (await afterRestart.recover(cancellationClient, revision))['status'],
        'cancelled',
      );
      await afterRestart.acknowledgeCancellation(cancellationClient, revision);
      expect(await afterRestart.load(), isNull);

      for (final invalid in [
        await registration(mode: 'online_only'),
        await registration(mode: 'standalone_offline'),
        await registration(offlineMode: 'online_only'),
        await registration(omitLease: true),
      ]) {
        await expectLater(
          protocol.verifyRegistration(invalid, requireOffline: false),
          throwsFormatException,
        );
      }
    },
  );
}
