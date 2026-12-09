import 'dart:convert';

import 'package:businessos_pharmacy/features/standalone/data/standalone_backup.dart';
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
    expect(
      () => jsonDecode(utf8.decode(bytes.sublist(0, bytes.length - 2))),
      throwsA(isA<FormatException>()),
    );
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
