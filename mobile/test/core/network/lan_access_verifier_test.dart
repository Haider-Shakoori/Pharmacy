import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/connection_profile.dart';
import 'package:businessos_pharmacy/core/network/deployment_mode.dart';
import 'package:businessos_pharmacy/core/network/lan_access_verifier.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  test('signed LAN delegation is origin, device, user and lifetime bound; never sends the cloud bearer', () async {
    final alg = Ed25519();
    final pair = await alg.newKeyPair();
    final pub = await pair.extractPublicKey();
    final now = DateTime.now().toUtc();
    final expiry = now.add(const Duration(hours: 1));
    final bytes = utf8.encode(
      jsonEncode({
        'v': 1,
        'purpose': 'mobile_lan_access',
        'origin': 'https://lan.example.test:8443',
        'tenant_id': 'tenant',
        'activation_id': 'a',
        'device_id': 'device',
        'user_id': '1',
        'issued_at': now.millisecondsSinceEpoch ~/ 1000,
        'expires_at': expiry.millisecondsSinceEpoch ~/ 1000,
      }),
    );
    final sig = await alg.sign(bytes, keyPair: pair);
    final token =
        'v1.${base64Url.encode(bytes)}.${base64Url.encode(sig.bytes)}';
    MobileRegistration registration({
      String device = 'device',
      String tenant = 'tenant',
      String actor = '1',
      String? lan,
    }) => MobileRegistration(
      tenantId: tenant,
      tenantName: 'Test',
      activationId: 'a',
      deviceId: device,
      accessToken: 'cloud-secret',
      accessExpiresAt: expiry,
      leaseToken: 'lease',
      leaseExpiresAt: expiry,
      userId: actor,
      userName: 'Test',
      userEmail: 'test@example.invalid',
      permissions: [],
      cloudBaseUrl: 'https://tenant.darmaltoon.com',
      leasePublicKey: base64Encode(pub.bytes),
      lanAccessToken: lan ?? token,
    );
    final user = registration();
    const verifier = LanAccessVerifier();
    expect((await verifier.origin(user))?.host, 'lan.example.test');
    expect(await verifier.origin(registration(device: 'other')), isNull);
    expect(await verifier.origin(registration(tenant: 'other')), isNull);
    expect(await verifier.origin(registration(actor: 'other')), isNull);
    expect(await verifier.origin(registration(lan: '${token}bad')), isNull);
    expect(await verifier.origin(user, clock: expiry), isNull);
    final endpoint = ServerEndpoint.fromInput(
      'https://lan.example.test:8443',
      ServerEndpointKind.local,
    );
    final bound = await const RegisteredServerPolicy().bindVerified(
      ConnectionProfile(mode: DeploymentMode.local, localEndpoint: endpoint),
      user,
    );
    expect(bound.localEndpoint?.uri, endpoint.uri);
    var calls = 0;
    final client = MockClient((request) async {
      calls++;
      expect(request.headers['authorization'], 'Bearer $token');
      return http.Response(
        jsonEncode({
          'data': {
            'stream': 'medicines',
            'data': <Object>[],
            'next_cursor': null,
            'has_more': false,
          },
        }),
        200,
      );
    });
    addTearDown(client.close);
    final transport = HttpMobileSyncTransport(client);
    await expectLater(
      transport.refreshSession(endpoint: endpoint, registration: user),
      throwsA(isA<Exception>()),
    );
    await expectLater(
      transport.pull(
        endpoint: ServerEndpoint.fromInput(
          'https://evil.example.test',
          ServerEndpointKind.local,
        ),
        registration: user,
        stream: 'medicines',
        cursor: null,
      ),
      throwsA(isA<Exception>()),
    );
    expect(calls, 0);
    await transport.pull(
      endpoint: endpoint,
      registration: user,
      stream: 'medicines',
      cursor: null,
    );
    expect(calls, 1);
  });
}
