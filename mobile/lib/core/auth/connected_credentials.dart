import 'dart:convert';
import 'dart:math';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Password verifier for an already server-authenticated connected user.
/// Separate from standalone owner credentials and never stores a raw password.
class ConnectedCredentials {
  ConnectedCredentials(this.store, {this.iterations = 600000});
  final SecureStore store;
  final int iterations;
  static String identity(MobileRegistration u) =>
      jsonEncode([u.tenantId, u.activationId, u.deviceId, u.userId]);
  String _key(MobileRegistration u) =>
      'connected.login.v1.${base64UrlEncode(utf8.encode(identity(u)))}';
  Future<bool> enrolled(MobileRegistration user) async =>
      await store.read(_key(user)) != null;
  Future<List<int>> _derive(String password, List<int> salt) async {
    final key = await Pbkdf2(
      macAlgorithm: Hmac.sha256(),
      iterations: iterations,
      bits: 256,
    ).deriveKey(secretKey: SecretKey(utf8.encode(password)), nonce: salt);
    return key.extractBytes();
  }

  Future<void> enrollAfterServerAuth(
    MobileRegistration user,
    String password,
  ) async {
    if (user.standalone || password.isEmpty || password.length > 256) {
      throw const FormatException('Invalid login credentials.');
    }
    final random = Random.secure();
    final salt = List<int>.generate(32, (_) => random.nextInt(256));
    final hash = await _derive(password, salt);
    await store.write(
      _key(user),
      jsonEncode({'salt': base64Encode(salt), 'hash': base64Encode(hash)}),
    );
    await store.delete('${_key(user)}.retry');
  }

  Future<bool> unlock(
    MobileRegistration user,
    String email,
    String password,
  ) async {
    if (user.standalone ||
        email.trim().toLowerCase() != user.userEmail.trim().toLowerCase() ||
        password.isEmpty ||
        password.length > 256) {
      return false;
    }
    final key = _key(user);
    final raw = await store.read(key);
    if (raw == null) return false;
    final now = DateTime.now().millisecondsSinceEpoch;
    final retry = int.tryParse(await store.read('$key.retry') ?? '') ?? 0;
    if (now < retry) return false;
    try {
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
        await store.write('$key.retry', (now + 3000).toString());
        return false;
      }
      await store.delete('$key.retry');
      return true;
    } on FormatException {
      return false;
    }
  }
}

final connectedCredentialsProvider = Provider<ConnectedCredentials>(
  (ref) => ConnectedCredentials(ref.watch(secureStoreProvider)),
);
