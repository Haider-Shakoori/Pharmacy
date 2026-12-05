import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/connection_profile.dart';
import 'package:businessos_pharmacy/core/network/lan_access_verifier.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';

/// The cloud origin is taken from the authenticated registration, never
/// from an editable or previously saved connection profile.
class RegisteredServerPolicy {
  const RegisteredServerPolicy();

  static bool trustedOrigin(Uri uri) =>
      uri.scheme == 'https' &&
      uri.port == 443 &&
      uri.userInfo.isEmpty &&
      !uri.hasQuery &&
      !uri.hasFragment &&
      (uri.host == 'darmaltoon.com' || uri.host.endsWith('.darmaltoon.com'));

  static bool sameOrigin(Uri a, Uri b) =>
      a.scheme == b.scheme && a.host == b.host && a.port == b.port;

  ServerEndpoint? cloud(MobileRegistration registration) {
    final raw = registration.cloudBaseUrl;
    if (registration.standalone) return null;
    final endpoint = ServerEndpoint.fromInput(
      raw == null || raw.trim().isEmpty ? 'https://darmaltoon.com' : raw,
      ServerEndpointKind.cloud,
    );
    final uri = endpoint.uri;
    // Older installed apps may retain the former BusinessOS pharmacy origin.
    // Migrate only that known legacy namespace to our fixed central API;
    // never forward its credentials to an arbitrary address.
    if (uri.scheme == 'https' &&
        uri.port == 443 &&
        uri.host.endsWith('.businessos.af')) {
      return ServerEndpoint.fromInput(
        'https://darmaltoon.com',
        ServerEndpointKind.cloud,
      );
    }
    if (!trustedOrigin(uri)) {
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
    // The enrolled tenant origin is the only credential destination.
    // A local server can use split-horizon DNS and the same trusted TLS name.
    final registered = cloud(registration);
    final local = profile.localEndpoint;
    return ConnectionProfile(
      mode: profile.mode,
      cloudEndpoint: registered,
      localEndpoint:
          local != null &&
              registered != null &&
              sameOrigin(local.uri, registered.uri)
          ? local
          : null,
    );
  }

  Future<ConnectionProfile> bindVerified(
    ConnectionProfile profile,
    MobileRegistration registration,
  ) async {
    final bound = bind(profile, registration);
    final local = profile.localEndpoint;
    if (bound.localEndpoint != null || local == null) return bound;
    final approved = await const LanAccessVerifier().origin(registration);
    if (approved == null || !sameOrigin(local.uri, approved)) return bound;
    return ConnectionProfile(
      mode: bound.mode,
      cloudEndpoint: bound.cloudEndpoint,
      localEndpoint: local,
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
