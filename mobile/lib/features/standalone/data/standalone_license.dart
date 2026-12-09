import 'dart:convert';
import 'dart:io';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/native_mode_session_guard.dart';
import 'package:businessos_pharmacy/core/licensing/native_operating_policy.dart';
import 'package:cryptography/cryptography.dart';

/// The trust root is injected in the final signed mobile build. An activation
/// package cannot provide its own trust key. Missing build config fails closed.
class StandaloneLicense {
  const StandaloneLicense({
    this.publicKey = const String.fromEnvironment(
      'DARMALTOON_OFFLINE_PUBLIC_KEY_B64',
    ),
  });
  final String publicKey;

  Future<MobileRegistration> verify(
    String token,
    String deviceId, {
    DateTime? now,
    bool allowExpired = false,
    bool allowReplacement = false,
  }) async {
    try {
      if (publicKey.isEmpty || token.length > 8192) {
        throw const FormatException('Missing trusted standalone license.');
      }
      final parts = token.trim().split('.');
      if (parts.length != 3 || parts.first != 'v1') {
        throw const FormatException('Invalid license format.');
      }
      final bytes = base64Url.decode(base64Url.normalize(parts[1]));
      final signature = base64Url.decode(base64Url.normalize(parts[2]));
      if (!await Ed25519().verify(
        bytes,
        signature: Signature(
          signature,
          publicKey: SimplePublicKey(
            base64Decode(publicKey),
            type: KeyPairType.ed25519,
          ),
        ),
      )) {
        throw const FormatException('Invalid license signature.');
      }
      final claims = jsonDecode(utf8.decode(bytes)) as Map<String, dynamic>;
      final purpose = claims['purpose'];
      if (claims['v'] != 1 ||
          (purpose != 'mobile_standalone' &&
              !(allowReplacement &&
                  purpose == 'mobile_standalone_replacement')) ||
          claims['device_id'] != deviceId ||
          !['active', 'trial'].contains(claims['subscription_status'])) {
        throw const FormatException('License is not valid for this device.');
      }
      if (claims.containsKey('native_policy') ||
          claims.containsKey('native_mode') ||
          claims.containsKey('policy_schema_version')) {
        final policy = claims['native_policy'];
        final platform = claims['platform'];
        if (policy is! Map<String, dynamic> ||
            platform is! String ||
            !['android', 'ios'].contains(platform) ||
            platform != Platform.operatingSystem ||
            NativeOperatingPolicy.fromVerifiedClaims(policy).mobile !=
                NativeOperatingMode.standaloneOffline) {
          throw const FormatException('Signed standalone mode required.');
        }
        requireNativeOperation(
          verifiedPolicy: policy,
          verifiedSession: claims,
          platform: platform,
          operation: NativeOperation.localTransaction,
        );
      }
      if (purpose == 'mobile_standalone_replacement' &&
          (claims['replaces_device_id'] is! String ||
              (claims['replaces_device_id'] as String).trim().isEmpty ||
              claims['revoked_old_device'] != true)) {
        throw const FormatException('Replacement authorization is incomplete.');
      }
      final issued = claims['issued_at'];
      final expires = claims['expires_at'];
      final clock =
          (now ?? DateTime.now()).toUtc().millisecondsSinceEpoch ~/ 1000;
      if (issued is! int ||
          expires is! int ||
          issued > clock + 300 ||
          expires <= issued ||
          (!allowExpired && expires <= clock)) {
        throw const FormatException('License is expired or not yet valid.');
      }
      String field(String name) {
        final value = claims[name];
        if (value == null || value.toString().trim().isEmpty) {
          throw const FormatException('Missing license identity.');
        }
        return value.toString();
      }

      final rawPermissions = claims['permissions'];
      if (rawPermissions is! List || rawPermissions.any((p) => p is! String)) {
        throw const FormatException('Invalid license permissions.');
      }
      final permissions = rawPermissions.cast<String>();
      final expiry = DateTime.fromMillisecondsSinceEpoch(
        expires * 1000,
        isUtc: true,
      );
      return MobileRegistration(
        tenantId: field('tenant_id'),
        tenantName: field('tenant_name'),
        activationId: field('activation_id'),
        deviceId: deviceId,
        accessToken: '',
        accessExpiresAt: expiry,
        leaseToken: token.trim(),
        leaseExpiresAt: expiry,
        leasePublicKey: publicKey,
        userId: field('user_id'),
        userName: field('user_name'),
        userEmail: field('user_email'),
        permissions: List.unmodifiable(permissions),
        subscriptionStatus: field('subscription_status'),
        subscriptionExpiresAt: expiry,
        standalone: true,
        supportsCreditSales: true,
        allowCreditSales: true,
      );
    } on FormatException {
      rethrow;
    } catch (_) {
      throw const FormatException('Standalone license verification failed.');
    }
  }

  Future<DateTime> issuedAt(MobileRegistration user) async {
    final verified = await verify(
      user.leaseToken,
      user.deviceId ?? '',
      allowExpired: true,
    );
    if (!user.standalone ||
        verified.tenantId != user.tenantId ||
        verified.activationId != user.activationId ||
        verified.userId != user.userId ||
        verified.tenantName != user.tenantName ||
        verified.userName != user.userName ||
        verified.userEmail != user.userEmail ||
        verified.leaseExpiresAt != user.leaseExpiresAt ||
        verified.permissions.length != user.permissions.length ||
        !verified.permissions.every(user.permissions.contains) ||
        user.accessToken.isNotEmpty ||
        user.cloudBaseUrl != null) {
      throw const FormatException('Stored license identity changed.');
    }
    final raw = jsonDecode(
      utf8.decode(
        base64Url.decode(base64Url.normalize(user.leaseToken.split('.')[1])),
      ),
    ) as Map<String, dynamic>;
    return DateTime.fromMillisecondsSinceEpoch(
      (raw['issued_at'] as int) * 1000,
      isUtc: true,
    );
  }
}
