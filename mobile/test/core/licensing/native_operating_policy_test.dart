import 'package:businessos_pharmacy/core/licensing/native_operating_policy.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  Map<String, Object?> policy(String desktop, String mobile) => {
    'schema_version': 2,
    'desktop': true,
    'mobile': true,
    'desktop_cloud_sync': desktop == 'hybrid',
    'desktop_mode': desktop,
    'mobile_mode': mobile,
    'offline_verification_seconds': 86400,
    'max_lan_terminals': 0,
  };

  test('all independent operating modes have distinct capabilities', () {
    for (final desktop in ['standalone_offline', 'online_only', 'hybrid']) {
      for (final mobile in ['standalone_offline', 'online_only', 'hybrid']) {
        final parsed = NativeOperatingPolicy.fromVerifiedClaims(
          policy(desktop, mobile),
        );
        expect(
          parsed.desktop.allowsLocalTransactions,
          desktop != 'online_only',
        );
        expect(
          parsed.mobile.allowsCloudOperations,
          mobile != 'standalone_offline',
        );
        expect(parsed.mobile.allowsSynchronization, mobile == 'hybrid');
      }
    }
  });

  test('missing, unknown and inconsistent modes fail closed', () {
    for (final value in [
      {...policy('online_only', 'hybrid'), 'schema_version': 1},
      {...policy('online_only', 'hybrid'), 'mobile_mode': null},
      policy('unknown', 'hybrid'),
      {...policy('online_only', 'hybrid'), 'desktop_cloud_sync': true},
      {...policy('online_only', 'hybrid'), 'max_lan_terminals': 1},
      {...policy('online_only', 'hybrid'), 'offline_verification_seconds': 0},
      {...policy('online_only', 'hybrid'), 'mobile': false},
    ]) {
      expect(
        () => NativeOperatingPolicy.fromVerifiedClaims(value),
        throwsFormatException,
      );
    }
  });
}
