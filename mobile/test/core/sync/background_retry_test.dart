import 'package:businessos_pharmacy/core/sync/background_retry.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('background retry increases delay and preserves identity', () {
    final now = DateTime.utc(2026, 12, 6);
    final first = BackgroundRetry('tenant/user/device', 0, now).next(now);
    final second = first.next(now);

    expect(first.identity, 'tenant/user/device');
    expect(first.attempts, 1);
    expect(first.notBefore, now.add(const Duration(minutes: 15)));
    expect(second.attempts, 2);
    expect(second.notBefore, now.add(const Duration(minutes: 30)));
  });

  test('malformed scheduler state is ignored', () {
    expect(
      BackgroundRetry.decode(
        '{"identity":"other","attempts":1,"not_before":0}',
        'current',
      ),
      isNull,
    );
  });
}
