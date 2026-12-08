import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:cryptography/cryptography.dart';

/// Only a cloud-signed, device/user-bound token is accepted by a separate
/// LAN authority. System TLS validation is still mandatory.
class LanAccessVerifier {
  const LanAccessVerifier();
  Future<Uri?> origin(MobileRegistration user, {DateTime? clock}) async {
    final token = user.lanAccessToken;
    final key = user.leasePublicKey;
    if (token == null ||
        token.length > 8192 ||
        key == null ||
        user.deviceId == null) {
      return null;
    }
    try {
      final parts = token.split('.');
      if (parts.length != 3 || parts.first != 'v1') return null;
      final data = base64Url.decode(base64Url.normalize(parts[1]));
      final signature = base64Url.decode(base64Url.normalize(parts[2]));
      final valid = await Ed25519().verify(
        data,
        signature: Signature(
          signature,
          publicKey: SimplePublicKey(
            base64Decode(key),
            type: KeyPairType.ed25519,
          ),
        ),
      );
      if (!valid) return null;
      final claims = jsonDecode(utf8.decode(data)) as Map<String, dynamic>;
      if (claims['v'] != 1 ||
          claims['purpose'] != 'mobile_lan_access' ||
          claims['tenant_id']?.toString() != user.tenantId ||
          claims['activation_id']?.toString() != user.activationId ||
          claims['device_id']?.toString() != user.deviceId ||
          claims['user_id']?.toString() != user.userId) {
        return null;
      }
      final now =
          (clock ?? DateTime.now()).toUtc().millisecondsSinceEpoch ~/ 1000;
      final issued = claims['issued_at'];
      final expiry = claims['expires_at'];
      if (issued is! int ||
          expiry is! int ||
          issued > now + 300 ||
          expiry <= now ||
          expiry <= issued ||
          expiry > user.accessExpiresAt.millisecondsSinceEpoch ~/ 1000 ||
          expiry > user.leaseExpiresAt.millisecondsSinceEpoch ~/ 1000) {
        return null;
      }
      final raw = claims['origin'];
      if (raw is! String || !raw.startsWith('https://')) return null;
      final endpoint = ServerEndpoint.fromInput(raw, ServerEndpointKind.local);
      return endpoint.isSecure ? endpoint.uri : null;
    } catch (_) {
      return null;
    }
  }
}
