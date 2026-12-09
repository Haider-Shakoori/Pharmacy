import 'dart:convert';
import 'dart:math';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';

class StandaloneCredentials {
  StandaloneCredentials(this.store, {this.iterations = 600000});
  final SecureStore store;
  final int iterations;

  String _key(MobileRegistration u) =>
      'standalone.owner.v1.${u.tenantId}.${u.deviceId}.${u.userId}';
  Future<List<int>> _derive(String password, List<int> salt) async {
    final key = await Pbkdf2(
      macAlgorithm: Hmac.sha256(),
      iterations: iterations,
      bits: 256,
    ).deriveKey(secretKey: SecretKey(utf8.encode(password)), nonce: salt);
    return key.extractBytes();
  }

  Future<void> enroll(MobileRegistration user, String password) async {
    if (!user.standalone || password.length < 10 || password.length > 256) {
      throw const FormatException('Use a local password of 10–256 characters.');
    }
    if (await store.read(_key(user)) != null) {
      if (!await unlock(user, password)) {
        throw StateError('The existing offline owner password is required.');
      }
      return;
    }
    final random = Random.secure();
    final salt = List<int>.generate(32, (_) => random.nextInt(256));
    final hash = await _derive(password, salt);
    await store.write(
      _key(user),
      jsonEncode({'salt': base64Encode(salt), 'hash': base64Encode(hash)}),
    );
  }

  Future<bool> unlock(MobileRegistration user, String password) async {
    if (!user.standalone || password.length > 256) return false;
    final raw = await store.read(_key(user));
    if (raw == null) return false;
    final key = '${_key(user)}.retry';
    final retry = int.tryParse(await store.read(key) ?? '') ?? 0;
    final now = DateTime.now().millisecondsSinceEpoch;
    if (now < retry) return false;
    final data = jsonDecode(raw) as Map<String, dynamic>;
    final actual = await _derive(
      password,
      base64Decode(data['salt'] as String),
    );
    final expected = base64Decode(data['hash'] as String);
    var diff = actual.length ^ expected.length;
    for (var i = 0; i < min(actual.length, expected.length); i++) {
      diff |= actual[i] ^ expected[i];
    }
    if (diff != 0) {
      await store.write(key, (now + 3000).toString());
      return false;
    }
    await store.delete(key);
    return true;
  }
}
