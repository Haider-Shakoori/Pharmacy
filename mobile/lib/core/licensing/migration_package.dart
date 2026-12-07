import 'dart:convert';

import 'package:cryptography/cryptography.dart';

/// Local, bounded encrypted envelope creation. Caller must establish verified
/// source bytes, owner authorization and the independently trusted recipient
/// key. This utility neither acquires a database nor grants upload authority.
class MigrationPackage {
  static const format = 'darmaltoon.migration-package.v1';
  static const maxSourceBytes = 32 * 1024 * 1024;

  static String _hex(List<int> bytes) =>
      bytes.map((byte) => byte.toRadixString(16).padLeft(2, '0')).join();

  static Future<String> seal({
    required List<int> source,
    required String expectedSourceDigest,
    required String scope,
    required List<int> recipientPublicKey,
    required String approvedRecipientDigest,
  }) async {
    final pattern = RegExp(r'^[0-9a-f]{64}$');
    if (source.isEmpty ||
        source.length > maxSourceBytes ||
        recipientPublicKey.length != 32 ||
        !pattern.hasMatch(scope) ||
        !pattern.hasMatch(expectedSourceDigest) ||
        !pattern.hasMatch(approvedRecipientDigest)) {
      throw const FormatException('Invalid migration package scope.');
    }
    final sha = Sha256();
    if (_hex((await sha.hash(source)).bytes) != expectedSourceDigest ||
        _hex((await sha.hash(recipientPublicKey)).bytes) !=
            approvedRecipientDigest) {
      throw const FormatException('Migration source or recipient changed.');
    }
    final exchange = X25519();
    final ephemeral = await exchange.newKeyPair();
    final ephemeralPublic = await ephemeral.extractPublicKey();
    final shared = await exchange.sharedSecretKey(
      keyPair: ephemeral,
      remotePublicKey: SimplePublicKey(
        recipientPublicKey,
        type: KeyPairType.x25519,
      ),
    );
    final salt = SecretKeyData.random(length: 32).bytes;
    final cipher = AesGcm.with256bits();
    final nonce = cipher.newNonce();
    final key = await Hkdf(hmac: Hmac.sha256(), outputLength: 32).deriveKey(
      secretKey: shared,
      nonce: salt,
      info: utf8.encode(format),
    );
    final header = <String, Object>{
      'format': format,
      'scope': scope,
      'source_sha256': expectedSourceDigest,
      'size': source.length,
      'recipient_sha256': approvedRecipientDigest,
      'ephemeral': base64Encode(ephemeralPublic.bytes),
      'salt': base64Encode(salt),
      'nonce': base64Encode(nonce),
    };
    final aad = utf8.encode(header.values.join('\n'));
    final box = await cipher.encrypt(
      source,
      secretKey: key,
      nonce: nonce,
      aad: aad,
    );
    return jsonEncode({
      ...header,
      'ciphertext': base64Encode(box.cipherText),
      'tag': base64Encode(box.mac.bytes),
    });
  }
}
