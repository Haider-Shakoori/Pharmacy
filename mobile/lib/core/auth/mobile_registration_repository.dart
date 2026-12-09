import 'dart:async';
import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';

class MobileRegistrationRepository {
  const MobileRegistrationRepository(this._store);

  // The app installs a scheduler hook. Headless engines still validate the
  // secure registration independently and never rely on this notification.
  static Future<void> Function()? onChanged;

  static const String _storageKey = 'pharmacy.mobile.registration.v1';

  final SecureStore _store;

  Future<MobileRegistration?> load() async {
    final String? raw = await _store.read(_storageKey);
    if (raw == null || raw.isEmpty) {
      return null;
    }

    try {
      final Object? decoded = jsonDecode(raw);
      if (decoded is! Map<String, dynamic>) {
        return null;
      }

      return MobileRegistration.fromJson(decoded);
    } on FormatException {
      return null;
    } on TypeError {
      return null;
    }
  }

  // Keep one in-flight gate across instances, but release it completely
  // when the queue drains. Do not retain a completed Future from a disposed
  // widget/test zone as the next operation's scheduler.
  static Future<void>? _tail;

  Future<T> _serialize<T>(Future<T> Function() operation) {
    final previous = _tail;
    final done = Completer<void>();
    _tail = done.future;
    return (() async {
      try {
        if (previous != null) await previous;
        final result = await NativeSyncLock.run(
          () => NativeSyncLock.run(operation, domain: 'online-checkout'),
          domain: 'registration',
        );
        final notify = onChanged;
        if (notify != null) await notify();
        return result;
      } finally {
        if (identical(_tail, done.future)) _tail = null;
        done.complete();
      }
    })();
  }

  Future<bool> _hasRetainedOperations() async =>
      await _store.read('darmaltoon.online.checkout.recovery.v1') != null ||
      await _store.read('darmaltoon.online.command.recovery.v1') != null;

  Future<void> save(MobileRegistration registration) => _serialize(() async {
    if (await _hasRetainedOperations()) {
      throw StateError('Resolve retained operations before replacing registration.');
    }
    await _store.write(_storageKey, jsonEncode(registration.toJson()));
  });

  Future<bool> replaceIfCurrent(
    MobileRegistration previous,
    MobileRegistration refreshed,
  ) => _serialize(() async {
    final current = await load();
    if (current == null ||
        current.tenantId != previous.tenantId ||
        current.activationId != previous.activationId ||
        current.deviceId != previous.deviceId ||
        current.userId != previous.userId ||
        current.accessToken != previous.accessToken ||
        current.leaseToken != previous.leaseToken) {
      return false;
    }
    if (await _hasRetainedOperations() &&
        (refreshed.tenantId != previous.tenantId ||
            refreshed.userId != previous.userId ||
            refreshed.activationId != previous.activationId ||
            refreshed.deviceId != previous.deviceId ||
            refreshed.standalone != previous.standalone ||
            refreshed.releasedProtocol != previous.releasedProtocol)) {
      return false;
    }
    await _store.write(_storageKey, jsonEncode(refreshed.toJson()));
    return true;
  });

  Future<bool> saveIfAbsent(MobileRegistration registration) =>
      _serialize(() async {
        // A corrupt or unknown prior record is not an empty installation.
        if (await _store.read(_storageKey) != null ||
            await _hasRetainedOperations()) {
          return false;
        }
        await _store.write(_storageKey, jsonEncode(registration.toJson()));
        return true;
      });

  Future<void> clear() => _serialize(() async {
    if (await _hasRetainedOperations()) {
      throw StateError('Resolve retained operations before removing registration.');
    }
    await _store.delete(_storageKey);
  });
}
