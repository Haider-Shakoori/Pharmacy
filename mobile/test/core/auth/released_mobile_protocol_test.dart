import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_test/flutter_test.dart';

class _Store implements SecureStore {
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

String _hex(List<int> bytes) =>
    bytes.map((x) => x.toRadixString(16).padLeft(2, '0')).join();
String _url(List<int> bytes) => base64UrlEncode(bytes).replaceAll('=', '');

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  test(
    'released offline authority binds key, user, policy and pinned signer',
    () async {
      final algorithm = Ed25519();
      final server = await algorithm.newKeyPair();
      final public = base64Encode((await server.extractPublicKey()).bytes);
      final seed = List<int>.generate(32, (i) => i + 1);
      final device = await algorithm.newKeyPairFromSeed(seed);
      final fingerprint = _hex(
        (await Sha256().hash([
          ...utf8.encode('ed25519'),
          0,
          ...(await device.extractPublicKey()).bytes,
        ])).bytes,
      );
      final store = _Store();
      await store.write('installation_id', 'device-a');
      await store.write(
        'darmaltoon.released-mobile.key.v2.device-a',
        base64Encode(seed),
      );
      await store.write(ReleasedMobileProtocol.marker, '1');
      final verifier = ReleasedMobileProtocol(
        store: store,
        publicKey: public,
        platform: 'android',
        useNativeKey: false,
      );
      Future<String> sign(Map<String, Object?> claims) async {
        final bytes = utf8.encode(jsonEncode(claims));
        final sig = await algorithm.sign(bytes, keyPair: server);
        return 'v1.' + _url(bytes) + '.' + _url(sig.bytes);
      }

      const now = 1796500000;
      final identity = <String, Object?>{
        'v': 1,
        'tenant_id': 'tenant-a',
        'subscription_id': 'subscription-a',
        'license_id': 'license-a',
        'license_version': 1,
        'entitlement_version': 1,
        'activation_id': 'activation-a',
        'device_id': 'device-a',
        'platform': 'android',
        'device_key_fingerprint': fingerprint,
        'issued_at': now,
      };
      final access = await sign({
        ...identity,
        'purpose': 'released_mobile_access',
        'user_id': 7,
        'session_version': 2,
        'permissions': ['pos.sell'],
        'expires_at': now + 900,
      });
      final lease = await sign({
        ...identity,
        'purpose': 'license_entitlements',
        'subscription_status': 'trial',
        'subscription_expires_at': now + 86400,
        'expires_at': now + 3600,
        'policy': {
          'schema_version': 1,
          'edition': 'mobile_only',
          'entitlement_version': 1,
          'mobile': true,
          'max_android_devices': 1,
          'max_ios_devices': 0,
          'offline_verification_seconds': 3600,
        },
      });
      final session = await sign({
        ...identity,
        'purpose': 'released_mobile_offline_session',
        'user_id': 7,
        'session_version': 2,
        'permissions': ['pos.sell'],
        'entitlement_sha256': _hex(
          (await Sha256().hash(utf8.encode(lease))).bytes,
        ),
        'expires_at': now + 3600,
      });
      MobileRegistration registration({
        String user = '7',
        List<String> permissions = const ['pos.sell'],
        String? offlineSession,
      }) => MobileRegistration(
        tenantId: 'tenant-a',
        tenantName: 'Fixture',
        activationId: 'activation-a',
        deviceId: 'device-a',
        accessToken: access,
        accessExpiresAt: DateTime.fromMillisecondsSinceEpoch(
          (now + 900) * 1000,
          isUtc: true,
        ),
        leaseToken: lease,
        leaseExpiresAt: DateTime.fromMillisecondsSinceEpoch(
          (now + 3600) * 1000,
          isUtc: true,
        ),
        userId: user,
        userName: 'Fixture User',
        userEmail: 'fixture@example.test',
        permissions: permissions,
        releasedProtocol: true,
        offlineSessionToken: offlineSession ?? session,
      );
      final valid = registration();
      expect(await verifier.requiredForInstallation(), isTrue);
      expect(
        (await verifier.verifyRegistration(
          valid,
          requireOffline: true,
        ))['platform'],
        'android',
      );
      expect(
        MobileRegistration.fromJson(valid.toJson()).offlineSessionToken,
        session,
      );
      await expectLater(
        verifier.verifyRegistration(
          registration(user: '8'),
          requireOffline: true,
        ),
        throwsFormatException,
      );
      await expectLater(
        verifier.verifyRegistration(
          registration(permissions: ['pos.sell', 'users.manage']),
          requireOffline: true,
        ),
        throwsFormatException,
      );
      await expectLater(
        verifier.verifyRegistration(
          registration(offlineSession: access),
          requireOffline: true,
        ),
        throwsFormatException,
      );
      await expectLater(
        ReleasedMobileProtocol(
          store: store,
          publicKey: public,
          platform: 'ios',
        ).verifyRegistration(valid, requireOffline: true),
        throwsFormatException,
      );
      await verifier.markDenied(valid);
      await expectLater(
        verifier.verifyRegistration(valid, requireOffline: true),
        throwsFormatException,
      );
      await store.delete(
        'darmaltoon.released-mobile.denied.tenant-a.activation-a',
      );
      await store.delete('darmaltoon.released-mobile.key.v2.device-a');
      await expectLater(
        verifier.verifyRegistration(valid, requireOffline: true),
        throwsFormatException,
      );
    },
  );

  test('released authority rejects LAN, lookalike hosts and non-HTTPS', () {
    expect(
      ReleasedMobileProtocol.isAuthority(
        Uri.parse('https://darmaltoon.com/api/v2'),
      ),
      isTrue,
    );
    for (final url in [
      'http://darmaltoon.com',
      'https://darmaltoon.com.example.test',
      'https://user@darmaltoon.com',
      'https://darmaltoon.com:8443',
      'https://192.168.1.1',
    ]) {
      expect(ReleasedMobileProtocol.isAuthority(Uri.parse(url)), isFalse);
    }
  });
}
