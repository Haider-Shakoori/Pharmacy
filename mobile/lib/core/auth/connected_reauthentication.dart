import 'package:businessos_pharmacy/core/auth/connected_activation.dart';
import 'package:businessos_pharmacy/core/auth/connected_credentials.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_client.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/device/device_identity_service.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Existing connected installations may legitimately receive a different
/// activation ID after license renewal or a different installation ID after
/// secure-storage recovery. Only fresh server authentication for the exact
/// original tenant and user may replace those bindings.
class ConnectedReauthentication {
  const ConnectedReauthentication(this.repository, this.credentials);
  final MobileRegistrationRepository repository;
  final ConnectedCredentials credentials;

  Future<MobileRegistration> replaceAfterServerAuth({
    required MobileRegistration previous,
    required MobileRegistration fresh,
    required String requestedDeviceId,
    required String password,
  }) async {
    if (previous.standalone ||
        fresh.standalone ||
        previous.tenantId != fresh.tenantId ||
        previous.userId != fresh.userId) {
      throw const MobileRegistrationException(
        'This sign-in belongs to a different pharmacy or user. Use the original account to retain access to existing records.',
      );
    }
    if (requestedDeviceId.trim().isEmpty ||
        fresh.deviceId != requestedDeviceId ||
        fresh.activationId.trim().isEmpty ||
        fresh.accessExpired ||
        fresh.accessToken.isEmpty) {
      throw const MobileRegistrationException(
        'The server did not return a valid activation for this installation. Please retry online.',
      );
    }
    final current = await repository.load();
    if (current == null ||
        current.standalone ||
        ConnectedCredentials.identity(current) !=
            ConnectedCredentials.identity(previous)) {
      throw const MobileRegistrationException(
        'The saved registration changed. Please sign in again.',
      );
    }
    // Preserve the tenant database and all pending/rejected records. The new
    // verifier is scoped to the fresh activation and installation identity.
    await credentials.enrollAfterServerAuth(fresh, password);
    final latest = await repository.load();
    if (latest == null ||
        latest.standalone ||
        ConnectedCredentials.identity(latest) !=
            ConnectedCredentials.identity(previous)) {
      throw const MobileRegistrationException(
        'The saved registration changed. Please sign in again.',
      );
    }
    if (!await repository.replaceIfCurrent(latest, fresh)) {
      throw const MobileRegistrationException(
        'The saved registration changed. Please sign in again.',
      );
    }
    return fresh;
  }
}

typedef ConnectedOnlineSignIn = Future<MobileRegistration> Function({
  MobileRegistration? previous,
  ConnectedActivation? activation,
  required String email,
  required String password,
});

final connectedOnlineSignInProvider = Provider<ConnectedOnlineSignIn>((ref) {
  return ({previous, activation, required email, required password}) async {
    final repository = ref.read(mobileRegistrationRepositoryProvider);
    final credentials = ref.read(connectedCredentialsProvider);
    final proof = previous?.accessToken ?? activation?.proof;
    if (proof == null || proof.isEmpty) {
      throw const MobileRegistrationException(
        'Activate the device before signing in.',
      );
    }
    final client = MobileRegistrationClient();
    try {
      final fresh = await client.loginActivated(
        endpoint: ServerEndpoint.fromInput(
          'https://darmaltoon.com',
          ServerEndpointKind.cloud,
        ),
        proof: proof,
        email: email,
        password: password,
      );
      if (previous != null) {
        // Server verifies the saved signed activation. No new license or
        // installation is requested, including after a password change.
        return await ConnectedReauthentication(
          repository,
          credentials,
        ).replaceAfterServerAuth(
          previous: previous,
          fresh: fresh,
          requestedDeviceId: previous.deviceId ?? fresh.deviceId ?? '',
          password: password,
        );
      }
      if (activation == null ||
          fresh.standalone ||
          fresh.tenantId != activation.tenantId ||
          fresh.activationId != activation.activationId ||
          fresh.deviceId != activation.deviceId ||
          fresh.accessExpired ||
          fresh.accessToken.isEmpty) {
        throw const MobileRegistrationException(
          'The login does not match this activated device.',
        );
      }
      if (await repository.load() != null) {
        throw const MobileRegistrationException(
          'The saved registration changed. Please sign in again.',
        );
      }
      await credentials.enrollAfterServerAuth(fresh, password);
      await repository.save(fresh);
      await ref.read(connectedActivationRepositoryProvider).clear();
      return fresh;
    } finally {
      client.close();
    }
  };
});

typedef ReleasedConnectedSignIn = Future<MobileRegistration> Function({
  MobileRegistration? previous,
  ConnectedActivation? activation,
  required String license,
  required String email,
  required String password,
});

final releasedConnectedSignInProvider = Provider<ReleasedConnectedSignIn>((
  ref,
) {
  return ({
    previous,
    activation,
    required license,
    required email,
    required password,
  }) async {
    final repository = ref.read(mobileRegistrationRepositoryProvider);
    final credentials = ref.read(connectedCredentialsProvider);
    final protocol = ReleasedMobileProtocol(
      store: ref.read(secureStoreProvider),
    );
    if (!await protocol.requiredForInstallation() &&
        previous?.releasedProtocol != true) {
      throw const MobileRegistrationException(
        'Released enrollment is not enabled.',
      );
    }
    final device = await ref.read(deviceIdentityServiceProvider).load();
    final client = MobileRegistrationClient(releasedProtocol: protocol);
    try {
      // The device-proof protocol verifies the signed response with the build-pinned key.
      final fresh = await client.register(
        endpoint: ReleasedMobileProtocol.endpoint,
        device: device,
        licenseKey: license,
        email: email,
        password: password,
      );
      if (!fresh.releasedProtocol ||
          fresh.standalone ||
          fresh.deviceId != device.installationId ||
          fresh.accessExpired ||
          fresh.accessToken.isEmpty ||
          fresh.activationId.isEmpty ||
          (activation != null && fresh.tenantId != activation.tenantId)) {
        throw const MobileRegistrationException(
          'Released activation does not match the installation.',
        );
      }
      if (previous != null) {
        if (await protocol.isOnlineOnlyCredential(previous) !=
            await protocol.isOnlineOnlyCredential(fresh)) {
          throw const MobileRegistrationException(
            'Operating mode changed. Retained transactions require reconciliation before switching.',
          );
        }
        // Keep original device/activation binding: pending branch namespaces
        // must remain recoverable, even when a license is renewed.
        if (previous.releasedProtocol &&
            (previous.activationId != fresh.activationId ||
                previous.deviceId != fresh.deviceId)) {
          throw const MobileRegistrationException(
            'The released device binding changed. Retained records require reconciliation.',
          );
        }
        return await ConnectedReauthentication(
          repository,
          credentials,
        ).replaceAfterServerAuth(
          previous: previous,
          fresh: fresh,
          requestedDeviceId: device.installationId,
          password: password,
        );
      }
      await credentials.enrollAfterServerAuth(fresh, password);
      if (!await repository.saveIfAbsent(fresh)) {
        throw const MobileRegistrationException(
          'The saved registration changed. Please sign in again.',
        );
      }
      await ref.read(connectedActivationRepositoryProvider).clear();
      return fresh;
    } finally {
      client.close();
    }
  };
});
