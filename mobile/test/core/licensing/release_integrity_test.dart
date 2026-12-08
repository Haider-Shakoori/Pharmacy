import 'dart:convert';
import 'dart:io';

import 'package:businessos_pharmacy/core/licensing/release_integrity.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_test/flutter_test.dart';

class _MemoryStore implements SecureStore {
  final _values = <String, String>{};

  @override
  Future<String?> read(String key) async => _values[key];

  @override
  Future<void> write(String key, String value) async {
    _values[key] = value;
  }

  @override
  Future<void> delete(String key) async {
    _values.remove(key);
  }
}

void main() {
  test('effective minimum version preserves both trusted floors', () {
    expect(
      ReleaseIntegrity.effectiveMinimumVersion('2.0.5', '2.0.10'),
      '2.0.10',
    );
    expect(ReleaseIntegrity.effectiveMinimumVersion('3.0.0', '2.9.9'), '3.0.0');
    expect(
      () => ReleaseIntegrity.effectiveMinimumVersion('2.0.5', '2.0'),
      throwsFormatException,
    );
  });

  test('signed local release records version floor and rejects replacement', () async {
    final directory = await Directory.systemTemp.createTemp('release-fixture-');
    try {
      final algorithm = Ed25519();
      final keyPair = await algorithm.newKeyPair();
      final publicKey = await keyPair.extractPublicKey();
      final store = _MemoryStore();
      final verifier = ReleaseIntegrity(
        store: store,
        publicKey: base64Encode(publicKey.bytes),
      );
      Future<void> verify(
        String version,
        String content, {
        String expectedChannel = 'stable',
        bool tamper = false,
      }) async {
        final name = 'darmaltoon-$version.apk';
        final artifact = File('${directory.path}/$name');
        final bytes = utf8.encode(content);
        final digest = (await Sha256().hash(bytes)).bytes
            .map((byte) => byte.toRadixString(16).padLeft(2, '0'))
            .join();
        final manifest = utf8.encode(
          jsonEncode({
            'schema_version': 1,
            'product': 'darmaltoon',
            'platform': 'android',
            'channel': 'stable',
            'version': version,
            'file_name': name,
            'byte_size': bytes.length,
            'sha256': digest,
            'download_url':
                'https://downloads.darmaltoon.com/releases/android/stable/$name',
          }),
        );
        final signature = await algorithm.sign([
          ...utf8.encode('darmaltoon:release-manifest:v1\u0000'),
          ...manifest,
        ], keyPair: keyPair);
        await artifact.writeAsBytes(tamper ? utf8.encode('evil') : bytes);
        await verifier.verifyLocal(
          canonicalManifest: manifest,
          detachedSignature: signature.bytes,
          artifact: artifact,
          platform: 'android',
          channel: expectedChannel,
          expectedVersion: version,
          minimumVersion: '2.0.0',
        );
      }

      await verify('2.0.5', 'demo');
      await verify('2.0.5', 'demo');
      await expectLater(verify('2.0.4', 'demo'), throwsFormatException);
      await expectLater(verify('2.0.5', 'evil'), throwsFormatException);
      await expectLater(
        verify('2.0.6', 'demo', expectedChannel: 'beta'),
        throwsFormatException,
      );
      await expectLater(
        verify('2.0.6', 'demo', tamper: true),
        throwsFormatException,
      );
      await verify('2.0.6', 'demo');
    } finally {
      await directory.delete(recursive: true);
    }
  });
}
