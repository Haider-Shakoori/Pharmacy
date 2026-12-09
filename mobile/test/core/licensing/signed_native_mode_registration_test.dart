import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_test/flutter_test.dart';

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
          'purpose': 'released_mobile_access',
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
