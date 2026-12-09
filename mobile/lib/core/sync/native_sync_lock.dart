import 'dart:async';
import 'dart:io';

import 'package:path_provider/path_provider.dart';
import 'package:sqlite3/sqlite3.dart';

/// SQLite's OS-backed writer lock coordinates separate Flutter engines. A
/// dedicated database avoids holding a transaction on pharmacy records during
/// network IO. Process death releases it without a clock-based lease takeover.
class NativeSyncLock {
  static final Object _zoneKey = Object();
  static String? _path;
  static final Set<String> _busy = {};

  static Future<void> initialize() async {
    if (!Platform.isAndroid && !Platform.isIOS) return;
    final directory = await getApplicationSupportDirectory();
    await directory.create(recursive: true);
    _path = '${directory.path}/darmaltoon_sync_coordination.sqlite';
  }

  static Future<T> run<T>(
    Future<T> Function() action, {
    String domain = 'sync',
  }) async {
    final held = Zone.current[_zoneKey] as Set<String>? ?? <String>{};
    if (held.contains(domain)) return action();
    if (!_busy.add(domain)) throw const SyncLockBusy();
    Database? lock;
    try {
      if (Platform.isAndroid || Platform.isIOS) {
        final path = _path;
        if (path == null) {
          throw StateError('Native sync lock is not initialized.');
        }
        lock = sqlite3.open('$path.$domain');
        try {
          lock.execute('BEGIN IMMEDIATE');
        } on SqliteException catch (error) {
          if (error.resultCode == 5 || error.resultCode == 6) {
            throw const SyncLockBusy();
          }
          rethrow;
        }
      }
      return await runZoned(
        action,
        zoneValues: {
          _zoneKey: {...held, domain},
        },
      );
    } finally {
      lock?.close();
      _busy.remove(domain);
    }
  }
}

class SyncLockBusy implements Exception {
  const SyncLockBusy();
  @override
  String toString() => 'Synchronization is already running.';
}
