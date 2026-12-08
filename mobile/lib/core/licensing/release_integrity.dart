import 'dart:convert';
import 'dart:io';

import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';

/// Local verification only. No download, installation or licensing side effects.
/// The key and minimum version must come from trusted build configuration.
class ReleaseIntegrity {
  ReleaseIntegrity({SecureStore? store, String? publicKey})
    : _store = store ?? EncryptedSecureStore(),
      _publicKey =
          publicKey ??
          const String.fromEnvironment('DARMALTOON_RELEASE_PUBLIC_KEY_B64');

  final SecureStore _store;
  final String _publicKey;
  static Future<void> _tail = Future<void>.value();
  static const _fields = [
    'schema_version',
    'product',
    'platform',
    'channel',
    'version',
    'file_name',
    'byte_size',
    'sha256',
    'download_url',
  ];
  static const _extensions = {
    'android': ['apk', 'aab'],
    'ios': ['ipa'],
    'windows': ['exe', 'msi'],
  };
  static final _version = RegExp(
    r'^(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})\.(0|[1-9][0-9]{0,8})$',
  );
  static final _digest = RegExp(r'^[a-f0-9]{64}$');
  static final _filename = RegExp(r'^darmaltoon-[a-z0-9]+(?:[._-][a-z0-9]+)*$');

  static bool _matches(RegExp pattern, String value) {
    final match = pattern.firstMatch(value);
    return match != null && match.start == 0 && match.end == value.length;
  }

  static int _compare(String a, String b) {
    if (!_matches(_version, a) || !_matches(_version, b)) {
      throw const FormatException('Invalid trusted release version.');
    }
    final left = a.split('.').map(int.parse).toList();
    final right = b.split('.').map(int.parse).toList();
    for (var i = 0; i < 3; i++) {
      final order = left[i].compareTo(right[i]);
      if (order != 0) return order;
    }
    return 0;
  }

  /// Both trusted floors must be valid; the higher one governs every phase.
  static String effectiveMinimumVersion(String buildFloor, String installed) =>
      _compare(buildFloor, installed) >= 0 ? buildFloor : installed;

  /// Authenticate the exact target before an explicit download. This does
  /// not advance the accepted-version floor or authorize an installation.
  Future<(String, int, String)> verifyMetadata({
    required List<int> canonicalManifest,
    required List<int> detachedSignature,
    required String platform,
    required String channel,
    required String expectedVersion,
    required String minimumVersion,
  }) async {
    final pinned = base64Decode(_publicKey);
    if (pinned.length != 32 ||
        base64Encode(pinned) != _publicKey ||
        canonicalManifest.length > 16384 ||
        detachedSignature.length != 64) {
      throw const FormatException('Invalid release verification inputs.');
    }
    final valid = await Ed25519().verify(
      [
        ...utf8.encode('darmaltoon:release-manifest:v1\u0000'),
        ...canonicalManifest,
      ],
      signature: Signature(
        detachedSignature,
        publicKey: SimplePublicKey(pinned, type: KeyPairType.ed25519),
      ),
    );
    if (!valid) throw const FormatException('Invalid release signature.');
    final raw = utf8.decode(canonicalManifest);
    final value = jsonDecode(raw);
    if (value is! Map<String, dynamic> ||
        value.keys.join(',') != _fields.join(',') ||
        jsonEncode(value) != raw ||
        value['schema_version'] is! int ||
        value['schema_version'] != 1 ||
        value['product'] != 'darmaltoon' ||
        value['platform'] != platform ||
        value['channel'] != channel ||
        value['version'] != expectedVersion ||
        !_extensions.containsKey(platform) ||
        !['stable', 'beta', 'internal'].contains(channel)) {
      throw const FormatException('Invalid or unexpected release manifest.');
    }
    final name = value['file_name'];
    final size = value['byte_size'];
    final hash = value['sha256'];
    if (name is! String ||
        name.length > 120 ||
        !_matches(_filename, name) ||
        !_extensions[platform]!.contains(name.split('.').last) ||
        size is! int ||
        size < 1 ||
        size > 536870912 ||
        hash is! String ||
        !_matches(_digest, hash) ||
        value['download_url'] !=
            'https://downloads.darmaltoon.com/releases/$platform/$channel/$name' ||
        _compare(expectedVersion, minimumVersion) < 0) {
      throw const FormatException('Release artifact policy rejected.');
    }
    final key = 'darmaltoon.release.accepted.v1.$platform.$channel';
    final known = await _store.read(key);
    if (known != null) {
      final parts = known.split(':');
      if (parts.length != 2 || !_matches(_digest, parts[1])) {
        throw const FormatException('Invalid stored release identity.');
      }
      final order = _compare(expectedVersion, parts[0]);
      if (order < 0 || (order == 0 && parts[1] != hash)) {
        throw const FormatException(
          'Release rollback or replacement rejected.',
        );
      }
    }

    return (name, size, hash);
  }

  /// Use a protected local spool. Verification does not authorize a later
  /// install or guarantee the file cannot be replaced after this call.
  Future<void> verifyLocal({
    required List<int> canonicalManifest,
    required List<int> detachedSignature,
    required File artifact,
    required String platform,
    required String channel,
    required String expectedVersion,
    required String minimumVersion,
  }) {
    final result = _tail.then((_) async {
      final metadata = await verifyMetadata(
        canonicalManifest: canonicalManifest,
        detachedSignature: detachedSignature,
        platform: platform,
        channel: channel,
        expectedVersion: expectedVersion,
        minimumVersion: minimumVersion,
      );
      final (name, size, hash) = metadata;
      final key = 'darmaltoon.release.accepted.v1.$platform.$channel';

      if (artifact.uri.pathSegments.last != name ||
          await FileSystemEntity.type(artifact.path, followLinks: false) !=
              FileSystemEntityType.file ||
          await artifact.length() != size) {
        throw const FormatException('Release file identity or size differs.');
      }
      final sink = Sha256().newHashSink();
      var count = 0;
      await for (final chunk in artifact.openRead()) {
        count += chunk.length;
        if (count > size) {
          throw const FormatException('Release file exceeds signed size.');
        }
        sink.add(chunk);
      }
      sink.close();
      final actual = (await sink.hash()).bytes
          .map((byte) => byte.toRadixString(16).padLeft(2, '0'))
          .join();
      if (count != size || actual != hash) {
        throw const FormatException('Release file integrity check failed.');
      }
      final accepted = '$expectedVersion:$hash';
      await _store.write(key, accepted);
      if (await _store.read(key) != accepted) {
        throw const FormatException(
          'Trusted release identity could not be saved.',
        );
      }
    });
    _tail = result.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return result;
  }
}
