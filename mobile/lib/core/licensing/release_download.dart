import 'dart:async';
import 'dart:io';

import 'package:businessos_pharmacy/core/licensing/release_integrity.dart';

/// Explicit, local-only preparation for a platform-approved installation.
/// No automatic downloads or installation. Do not use in standalone mode
/// without an explicit, authorized update action.
class ReleaseDownload {
  ReleaseDownload(this.integrity);

  final ReleaseIntegrity integrity;

  Future<File> prepare({
    required List<int> canonicalManifest,
    required List<int> detachedSignature,
    required String platform,
    required String channel,
    required String expectedVersion,
    required String minimumVersion,
    required Directory privateSpool,
  }) async {
    final (name, size, _) = await integrity.verifyMetadata(
      canonicalManifest: canonicalManifest,
      detachedSignature: detachedSignature,
      platform: platform,
      channel: channel,
      expectedVersion: expectedVersion,
      minimumVersion: minimumVersion,
    );
    if (await FileSystemEntity.type(privateSpool.path, followLinks: false) !=
        FileSystemEntityType.directory) {
      throw const FormatException('Private update workspace is unavailable.');
    }

    final workspace = await privateSpool.createTemp('release-');
    final artifact = File.fromUri(workspace.uri.resolve(name));
    final uri = Uri.https(
      'downloads.darmaltoon.com',
      '/releases/$platform/$channel/$name',
    );
    final client = HttpClient()
      ..connectionTimeout = const Duration(seconds: 15)
      ..autoUncompress = false;
    final elapsed = Stopwatch()..start();
    const limit = Duration(minutes: 5);

    try {
      final request = await client
          .getUrl(uri)
          .timeout(const Duration(seconds: 15));
      request.followRedirects = false;
      request.headers.set(HttpHeaders.acceptEncodingHeader, 'identity');
      final response = await request.close().timeout(
        const Duration(seconds: 30),
      );
      if (response.statusCode != 200 ||
          (response.contentLength >= 0 && response.contentLength != size) ||
          (response.headers.value(HttpHeaders.contentEncodingHeader) ??
                  'identity') !=
              'identity') {
        throw const FormatException('Unexpected release download response.');
      }

      final target = await artifact.open(mode: FileMode.writeOnly);
      try {
        var received = 0;
        await for (final chunk in response.timeout(
          const Duration(seconds: 20),
        )) {
          received += chunk.length;
          if (received > size || elapsed.elapsed > limit) {
            throw const FormatException(
              'Release download exceeded its signed size or timeout.',
            );
          }
          await target.writeFrom(chunk);
        }
        if (received != size) {
          throw const FormatException('Release download was incomplete.');
        }
        await target.flush();
      } finally {
        await target.close();
      }
      await integrity.verifyLocal(
        canonicalManifest: canonicalManifest,
        detachedSignature: detachedSignature,
        artifact: artifact,
        platform: platform,
        channel: channel,
        expectedVersion: expectedVersion,
        minimumVersion: minimumVersion,
      );
      return artifact;
    } on Object {
      await workspace.delete(recursive: true);
      rethrow;
    } finally {
      client.close(force: true);
    }
  }
}
