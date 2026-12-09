import 'package:businessos_pharmacy/core/licensing/native_mode_session_guard.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  final policy = <String, Object?>{
    'schema_version': 2,
    'entitlement_version': 7,
    'desktop': true,
    'mobile': true,
    'desktop_cloud_sync': false,
    'desktop_mode': 'standalone_offline',
    'mobile_mode': 'online_only',
    'offline_verification_seconds': 86400,
    'max_lan_terminals': 0,
    'max_windows_devices': 1,
    'max_android_devices': 1,
    'max_ios_devices': 1,
  };
  final session = <String, Object?>{
    'policy_schema_version': 2,
    'entitlement_version': 7,
    'platform': 'ios',
    'native_mode': 'online_only',
  };

  void require(NativeOperation operation, Map<String, Object?> claims) {
    requireNativeOperation(
      verifiedPolicy: policy,
      verifiedSession: claims,
      platform: 'ios',
      operation: operation,
    );
  }

  test('online only authorizes cloud operations but no local mutations', () {
    require(NativeOperation.licenseVerification, session);
    require(NativeOperation.cloudOperation, session);
    for (final operation in [
      NativeOperation.localTransaction,
      NativeOperation.synchronization,
    ]) {
      expect(() => require(operation, session), throwsFormatException);
    }
  });

  test('wrong platform, revision or operating mode is rejected', () {
    for (final claims in [
      {...session, 'platform': 'windows'},
      {...session, 'entitlement_version': 6},
      {...session, 'native_mode': 'hybrid'},
      {...session, 'policy_schema_version': 1},
    ]) {
      expect(
        () => require(NativeOperation.cloudOperation, claims),
        throwsFormatException,
      );
    }
  });
}
