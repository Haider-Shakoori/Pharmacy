import 'dart:math';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';

/// Persist a nondecreasing clock anchor, including expired observations.
/// A process monotonic clock is supplementary; it does not claim hardware
/// anti-rollback or continuity through an operating-system reinstall.
class ReleasedMobileClock {
  static final _elapsed = Stopwatch()..start();
  static final Map<String, (int, int)> _anchors = {};
  static Future<void> _tail = Future<void>.value();

  static String anchorKey(MobileRegistration registration) =>
      'offline_lease.max_seen_epoch.v2.' +
      registration.tenantId +
      '.' +
      (registration.deviceId ?? 'unknown');

  static Future<int> observe(
    SecureStore store,
    String key,
    int wallEpoch, {
    int? databaseEpoch,
    int? issuedEpoch,
  }) {
    final result = _tail.then((_) async {
      final prior = int.tryParse(await store.read(key) ?? '');
      final stamp = _elapsed.elapsed.inSeconds;
      final process = _anchors[key];
      final int monotonic = process == null
          ? 0
          : process.$1 + max<int>(0, stamp - process.$2);
      final int floor = <int>[
        prior ?? 0,
        databaseEpoch ?? 0,
        issuedEpoch ?? 0,
        monotonic,
      ].reduce(max<int>);
      final int high = max<int>(floor, wallEpoch);
      await store.write(key, high.toString());
      _anchors[key] = (high, stamp);
      return floor;
    });
    _tail = result.then<void>((_) {}, onError: (Object _, StackTrace __) {});
    return result;
  }
}
