import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_credentials.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_license.dart';
import 'package:cryptography/cryptography.dart';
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
  test('standalone enrollment checks signature, purpose, device and lifetime', () async {
    final algorithm = Ed25519();
    final pair = await algorithm.newKeyPair();
    final public = await pair.extractPublicKey();
    final verifier = StandaloneLicense(publicKey: base64Encode(public.bytes));
    final now = DateTime.now().toUtc();
    final claims = <String, Object>{
      'v': 1,
      'purpose': 'mobile_standalone',
      'device_id': 'device',
      'tenant_id': 'tenant',
      'tenant_name': 'Pharmacy',
      'activation_id': 'activation',
      'user_id': '1',
      'user_name': 'Owner',
      'user_email': 'owner@example.test',
      'subscription_status': 'active',
      'permissions': ['pos.sell'],
      'issued_at': now.millisecondsSinceEpoch ~/ 1000,
      'expires_at':
          now.add(const Duration(days: 7)).millisecondsSinceEpoch ~/ 1000,
    };
    Future<String> token(Map<String, Object> data) async {
      final bytes = utf8.encode(jsonEncode(data));
      final signature = await algorithm.sign(bytes, keyPair: pair);
      return 'v1.${base64UrlEncode(bytes).replaceAll("=", "")}.${base64UrlEncode(signature.bytes).replaceAll("=", "")}';
    }

    final valid = await token(claims);
    final user = await verifier.verify(valid, 'device');
    expect(user.standalone, isTrue);
    expect(user.accessToken, isEmpty);
    expect(MobileRegistration.fromJson(user.toJson()).standalone, isTrue);
    await verifier.issuedAt(user);
    await expectLater(
      verifier.verify(valid, 'other-device'),
      throwsFormatException,
    );
    await expectLater(
      verifier.verify(valid, 'device', now: now.add(const Duration(days: 8))),
      throwsFormatException,
    );
    await expectLater(
      verifier.verify(
        await token({...claims, 'purpose': 'mobile_access'}),
        'device',
      ),
      throwsFormatException,
    );
    await expectLater(
      const StandaloneLicense(publicKey: '').verify(valid, 'device'),
      throwsFormatException,
    );
    final parts = valid.split('.');
    await expectLater(
      verifier.verify(
        'v1.${base64UrlEncode(utf8.encode(jsonEncode({
          ...claims,
          "permissions": ["accounting.manage"],
        })))}.${parts[2]}',
        'device',
      ),
      throwsFormatException,
    );
    final scope = LocalDatabaseScope.forStandalone('tenant', 'device', '1');
    expect(
      scope.databaseName,
      isNot(LocalDatabaseScope.forTenant('tenant').databaseName),
    );
    expect(
      scope.databaseName,
      isNot(
        LocalDatabaseScope.forStandalone('tenant', 'other', '1').databaseName,
      ),
    );
    final store = MemoryStore();
    final credentials = StandaloneCredentials(store, iterations: 1000);
    await credentials.enroll(user, 'test-password-123');
    expect(store.values.values.join(), isNot(contains('test-password-123')));
    expect(await credentials.unlock(user, 'test-password-123'), isTrue);
    expect(await credentials.unlock(user, 'incorrect-password'), isFalse);
    expect(await credentials.unlock(user, 'test-password-123'), isFalse);
  });
}
