import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/connection_profile.dart';
import 'package:businessos_pharmacy/core/network/deployment_mode.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/testing.dart';

void main() {
  final user = MobileRegistration(
    tenantId: 'tenant',
    tenantName: 'Test',
    activationId: 'a',
    accessToken: 'token',
    accessExpiresAt: DateTime(2030),
    leaseToken: 'lease',
    leaseExpiresAt: DateTime(2030),
    userId: '1',
    userName: 'Test',
    userEmail: 'test@example.invalid',
    permissions: [],
    cloudBaseUrl: 'https://tenant.darmaltoon.com',
    leasePublicKey: 'key',
  );
  test(
    'configured LAN or forged cloud URL cannot receive enrolled credentials',
    () {
      const policy = RegisteredServerPolicy();
      final profile = ConnectionProfile(
        mode: DeploymentMode.automatic,
        cloudEndpoint: ServerEndpoint.fromInput(
          'https://other.darmaltoon.com',
          ServerEndpointKind.cloud,
        ),
        localEndpoint: ServerEndpoint.fromInput(
          'https://untrusted.example',
          ServerEndpointKind.local,
        ),
      );
      final bound = policy.bind(profile, user);
      expect(bound.cloudEndpoint!.uri.host, 'tenant.darmaltoon.com');
      expect(bound.localEndpoint, isNull);
      expect(
        policy
            .bind(
              ConnectionProfile(
                mode: DeploymentMode.local,
                localEndpoint: ServerEndpoint.fromInput(
                  'https://tenant.darmaltoon.com',
                  ServerEndpointKind.local,
                ),
              ),
              user,
            )
            .localEndpoint,
        isNotNull,
      );
    },
  );
  test('transport refuses wrong origin before making a request', () async {
    var calls = 0;
    final client = MockClient((_) async {
      calls++;
      throw StateError('unexpected request');
    });
    addTearDown(client.close);
    await expectLater(
      HttpMobileSyncTransport(client).refreshSession(
        endpoint: ServerEndpoint.fromInput(
          'https://other.darmaltoon.com',
          ServerEndpointKind.cloud,
        ),
        registration: user,
      ),
      throwsA(isA<Exception>()),
    );
    expect(calls, 0);
  });
}
