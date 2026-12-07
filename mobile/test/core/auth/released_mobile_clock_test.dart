import 'package:businessos_pharmacy/core/licensing/released_mobile_clock.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:flutter_test/flutter_test.dart';

class _Store implements SecureStore {
  final values = <String, String>{};
  @override
  Future<String?> read(String key) async => values[key];
  @override
  Future<void> write(String key, String value) async {
    values[key] = value;
  }

  @override
  Future<void> delete(String key) async {
    values.remove(key);
  }
}

void main() {
  test(
    'released clock retains expired and concurrent high-water observations',
    () async {
      final store = _Store();
      const key = 'clock-fixture';
      await ReleasedMobileClock.observe(store, key, 1000, issuedEpoch: 990);
      final observations = await Future.wait([
        ReleasedMobileClock.observe(store, key, 2000),
        ReleasedMobileClock.observe(store, key, 1100),
      ]);
      expect(observations.last, greaterThanOrEqualTo(2000));
      expect(int.parse((await store.read(key))!), greaterThanOrEqualTo(2000));
      expect(
        await ReleasedMobileClock.observe(store, key, 900),
        greaterThanOrEqualTo(2000),
      );
    },
  );
}
