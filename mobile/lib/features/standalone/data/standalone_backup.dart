import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:cryptography/cryptography.dart';
import 'package:path_provider/path_provider.dart';

/// Portable, authenticated standalone backup envelope.  Credentials, device
/// keys and signing material are deliberately not part of the payload.
class StandaloneBackupCodec {
  static const format = 'darmaltoon-standalone-backup';
  static const version = 1;

  static Future<List<int>> encode({
    required Map<String, dynamic> identity,
    required Map<String, dynamic> database,
    required String password,
  }) async {
    if (password.length < 10) {
      throw const FormatException(
        'Backup password must be at least 10 characters.',
      );
    }
    final random = Random.secure();
    final salt = List<int>.generate(32, (_) => random.nextInt(256));
    final nonce = List<int>.generate(12, (_) => random.nextInt(256));
    final key = await Pbkdf2(
      macAlgorithm: Hmac.sha256(),
      iterations: 600000,
      bits: 256,
    ).deriveKey(secretKey: SecretKey(utf8.encode(password)), nonce: salt);
    final header = <String, dynamic>{
      'format': format,
      'version': version,
      'identity': identity,
    };
    final box = await AesGcm.with256bits().encrypt(
      utf8.encode(jsonEncode(database)),
      secretKey: key,
      nonce: nonce,
      aad: utf8.encode(jsonEncode(header)),
    );
    return utf8.encode(
      jsonEncode({
        ...header,
        'salt': base64Encode(salt),
        'nonce': base64Encode(nonce),
        'ciphertext': base64Encode(box.cipherText),
        'mac': base64Encode(box.mac.bytes),
      }),
    );
  }

  static Future<Map<String, dynamic>> decode(
    List<int> bytes,
    String password,
    Map<String, dynamic> expectedIdentity,
  ) async {
    final envelope = jsonDecode(utf8.decode(bytes)) as Map<String, dynamic>;
    if (envelope['format'] != format || envelope['version'] != version) {
      throw const FormatException('Unsupported backup format.');
    }
    final identity = Map<String, dynamic>.from(envelope['identity'] as Map);
    if (jsonEncode(identity) != jsonEncode(expectedIdentity)) {
      throw StateError('This backup belongs to another pharmacy or device.');
    }
    final header = {'format': format, 'version': version, 'identity': identity};
    final key =
        await Pbkdf2(
          macAlgorithm: Hmac.sha256(),
          iterations: 600000,
          bits: 256,
        ).deriveKey(
          secretKey: SecretKey(utf8.encode(password)),
          nonce: base64Decode(envelope['salt'] as String),
        );
    final clear = await AesGcm.with256bits().decrypt(
      SecretBox(
        base64Decode(envelope['ciphertext'] as String),
        nonce: base64Decode(envelope['nonce'] as String),
        mac: Mac(base64Decode(envelope['mac'] as String)),
      ),
      secretKey: key,
      aad: utf8.encode(jsonEncode(header)),
    );
    return Map<String, dynamic>.from(jsonDecode(utf8.decode(clear)) as Map);
  }
}

class StandaloneBackupFiles {
  static Future<Directory> directory() async {
    final root = await getApplicationSupportDirectory();
    final dir = Directory('${root.path}/standalone-backups');
    if (!dir.existsSync()) await dir.create(recursive: true);
    return dir;
  }

  static Future<File> write(List<int> bytes) async {
    final dir = await directory();
    final file = File(
      '${dir.path}/backup-${DateTime.now().toUtc().toIso8601String().replaceAll(':', '-')}.dbackup',
    );
    return file..writeAsBytesSync(bytes, flush: true);
  }
}
