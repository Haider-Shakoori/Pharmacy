import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/connection_profile.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';

/// The cloud origin is taken from the authenticated registration, never
/// from an editable or previously saved connection profile.
class RegisteredServerPolicy {
  const RegisteredServerPolicy();

  ServerEndpoint? cloud(MobileRegistration registration) {
    final raw = registration.cloudBaseUrl;
    if (raw == null || raw.trim().isEmpty) return null;
    final endpoint = ServerEndpoint.fromInput(raw, ServerEndpointKind.cloud);
    final uri = endpoint.uri;
    if (!uri.host.endsWith('.darmaltoon.com') || uri.port != 443) {
      throw const FormatException(
        'Registered cloud server must use a Darmaltoon tenant HTTPS origin.',
      );
    }
    return endpoint;
  }

  ConnectionProfile bind(
    ConnectionProfile profile,
    MobileRegistration registration,
  ) {
    // HTTP LAN may be used for legacy unauthenticated probes, but never
    // transmit mobile bearer credentials over plaintext transport.
    final local = profile.localEndpoint;
    return ConnectionProfile(
      mode: profile.mode,
      cloudEndpoint: cloud(registration),
      localEndpoint:
          local != null &&
              local.isSecure &&
              registration.leasePublicKey != null &&
              registration.leasePublicKey!.isNotEmpty
          ? local
          : null,
    );
  }

  Uri requireCloud(MobileRegistration registration) {
    final endpoint = cloud(registration);
    if (endpoint == null) {
      throw StateError(
        'Re-register this device to restore its pharmacy cloud address.',
      );
    }
    return endpoint.uri;
  }
}
