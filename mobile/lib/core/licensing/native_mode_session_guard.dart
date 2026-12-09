import 'package:businessos_pharmacy/core/licensing/native_operating_policy.dart';

enum NativeOperation {
  licenseVerification,
  localTransaction,
  cloudOperation,
  synchronization,
}

/// Call only after verifying both signed envelopes, their identity, expiry,
/// and current device proof. This is an additional restriction, not a grant.
void requireNativeOperation({
  required Map<String, Object?> verifiedPolicy,
  required Map<String, Object?> verifiedSession,
  required String platform,
  required NativeOperation operation,
}) {
  final policy = NativeOperatingPolicy.fromVerifiedClaims(verifiedPolicy);
  final mode = switch (platform) {
    'android' || 'ios' => policy.mobile,
    'windows' => policy.desktop,
    _ => throw const FormatException('Unsupported native platform.'),
  };
  final limit = verifiedPolicy['max_${platform}_devices'];
  final revision = verifiedPolicy['entitlement_version'];
  if (mode == NativeOperatingMode.disabled ||
      limit is! int ||
      limit < 1 ||
      revision is! int ||
      revision < 1 ||
      verifiedSession['policy_schema_version'] != 2 ||
      verifiedSession['entitlement_version'] != revision ||
      verifiedSession['platform'] != platform ||
      NativeOperatingMode.parse(verifiedSession['native_mode']) != mode) {
    throw const FormatException('Native mode session mismatch.');
  }
  final allowed = switch (operation) {
    NativeOperation.licenseVerification => true,
    NativeOperation.localTransaction => mode.allowsLocalTransactions,
    NativeOperation.cloudOperation => mode.allowsCloudOperations,
    NativeOperation.synchronization => mode.allowsSynchronization,
  };
  if (!allowed) {
    throw const FormatException('Operation not allowed in this mode.');
  }
}
