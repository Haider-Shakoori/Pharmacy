import 'dart:convert';
import 'dart:io';

import 'package:businessos_pharmacy/features/standalone/data/standalone_backup.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('standalone backup is authenticated and round-trips', () async {
    final identity = {'tenant': 't1', 'device': 'd1'};
    final bytes = await StandaloneBackupCodec.encode(
      identity: identity,
      database: {
        'tables': {
          'local_finance_invoices': [
            {'id': 'i1', 'total': '10'},
          ],
        },
      },
      password: 'correct horse battery staple',
    );
    final decoded = await StandaloneBackupCodec.decode(
      bytes,
      'correct horse battery staple',
      identity,
    );
    expect(decoded['tables'], isNotNull);
    final envelope = jsonDecode(utf8.decode(bytes)) as Map<String, dynamic>;
    final cipher = base64Decode(envelope['ciphertext'] as String);
    cipher[0] ^= 1;
    final corrupted = utf8.encode(
      jsonEncode({...envelope, 'ciphertext': base64Encode(cipher)}),
    );
    await expectLater(
      StandaloneBackupCodec.decode(
        corrupted,
        'correct horse battery staple',
        identity,
      ),
      throwsA(isA<SecretBoxAuthenticationError>()),
    );
    final invalidNonce = utf8.encode(
      jsonEncode({
        ...envelope,
        'nonce': base64Encode([1]),
      }),
    );
    await expectLater(
      StandaloneBackupCodec.decode(
        invalidNonce,
        'correct horse battery staple',
        identity,
      ),
      throwsA(isA<FormatException>()),
    );
    expect(
      () => jsonDecode(utf8.decode(bytes.sublist(0, bytes.length - 2))),
      throwsA(isA<FormatException>()),
    );
  });

  test('backup writer publishes complete distinct files', () async {
    final directory = await Directory.systemTemp.createTemp('backup-test-');
    addTearDown(() => directory.delete(recursive: true));
    final files = await Future.wait([
      StandaloneBackupFiles.writeInDirectory(directory, [1, 2, 3]),
      StandaloneBackupFiles.writeInDirectory(directory, [4, 5, 6]),
    ]);
    expect(files.first.path, isNot(files.last.path));
    expect(await files.first.readAsBytes(), [1, 2, 3]);
    expect(await files.last.readAsBytes(), [4, 5, 6]);
    final entries = await directory.list().toList();
    expect(entries, hasLength(2));
    expect(entries.every((entry) => entry.path.endsWith('.dbackup')), isTrue);
  });

  test('backup identity is enforced', () async {
    final bytes = await StandaloneBackupCodec.encode(
      identity: {'tenant': 't1'},
      database: {},
      password: 'a secure backup password',
    );
    expect(
      () => StandaloneBackupCodec.decode(bytes, 'a secure backup password', {
        'tenant': 'other',
      }),
      throwsA(isA<StateError>()),
    );
  });
}
