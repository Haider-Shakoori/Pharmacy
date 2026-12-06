import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';

class MobileRegistrationRepository {
  const MobileRegistrationRepository(this._store);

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

  // Serialize changes across repository instances in the app isolate.
  static Future<void> _tail = Future<void>.value();

  Future<T> _serialize<T>(Future<T> Function() operation) {
    final next = _tail.then((_) => operation());
    _tail = next.then<void>((_) {}, onError: (Object _, StackTrace __) {});
    return next;
  }

  Future<void> save(MobileRegistration registration) =>
      _serialize(() => _store.write(_storageKey, jsonEncode(registration.toJson())));

  Future<bool> replaceIfCurrent(MobileRegistration previous, MobileRegistration refreshed) =>
      _serialize(() async {
        final current = await load();
        if (current == null || current.tenantId != previous.tenantId ||
            current.activationId != previous.activationId ||
            current.deviceId != previous.deviceId || current.userId != previous.userId ||
            current.accessToken != previous.accessToken || current.leaseToken != previous.leaseToken) {
          return false;
        }
        await _store.write(_storageKey, jsonEncode(refreshed.toJson()));
        return true;
      });

  Future<void> clear() => _serialize(() => _store.delete(_storageKey));
}
