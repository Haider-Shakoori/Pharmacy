import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration_client.dart';
import 'package:businessos_pharmacy/core/device/device_identity.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;

void main() {
  test('register posts the Laravel mobile registration contract', () async {
    final _RecordingClient client = _RecordingClient(_registrationResponse);
    final MobileRegistrationClient registrationClient =
        MobileRegistrationClient(client: client);

    final result = await registrationClient.register(
      endpoint: ServerEndpoint.fromInput(
        'https://darmaltoon.com',
        ServerEndpointKind.cloud,
      ),
      device: _device,
      licenseKey: ' PHM-TEST ',
      email: ' pharmacist@example.test ',
      password: 'password-for-test-only',
    );

    expect(client.request.url.path, '/api/v1/mobile/register');
    expect(client.body['license_key'], 'PHM-TEST');
    expect(client.body['email'], 'pharmacist@example.test');
    expect(client.body['device_id'], 'install-1');
    expect(result.tenantId, 'tenant-1');
    expect(result.permissions, contains('pos.sell'));
  });

  test(
    'trial registration uses the dedicated Laravel trial endpoint',
    () async {
      final _RecordingClient client = _RecordingClient(_registrationResponse);
      final MobileRegistrationClient registrationClient =
          MobileRegistrationClient(client: client);

      await registrationClient.startTrial(
        endpoint: ServerEndpoint.fromInput(
          'https://darmaltoon.com',
          ServerEndpointKind.cloud,
        ),
        device: _device,
        pharmacyCode: ' Kabul-Central ',
        email: 'owner@example.test',
        password: 'password-for-test-only',
      );

      expect(client.request.url.path, '/api/v1/mobile/trial/register');
      expect(client.body['pharmacy_code'], 'kabul-central');
    },
  );

  test(
    'server validation errors are exposed without leaking credentials',
    () async {
      final _RecordingClient client = _RecordingClient(
        (http.BaseRequest request) => http.Response(
          jsonEncode(<String, Object>{
            'message': 'The license key is invalid.',
            'errors': <String, List<String>>{
              'license_key': <String>['The license key is invalid.'],
            },
          }),
          422,
          request: request,
        ),
      );
      final MobileRegistrationClient registrationClient =
          MobileRegistrationClient(client: client);

      try {
        await registrationClient.register(
          endpoint: ServerEndpoint.fromInput(
            'https://darmaltoon.com',
            ServerEndpointKind.cloud,
          ),
          device: _device,
          licenseKey: 'PHM-TEST',
          email: 'owner@example.test',
          password: 'password-for-test-only',
        );
        fail('Expected registration validation to fail.');
      } on MobileRegistrationException catch (error) {
        expect(error.message, contains('invalid'));
        expect(error.message, isNot(contains('password-for-test-only')));
      }
    },
  );

  test('temporary server failures are marked retryable', () async {
    final _RecordingClient client = _RecordingClient(
      (http.BaseRequest request) => http.Response(
        '{"message":"Service unavailable"}',
        503,
        request: request,
      ),
    );
    final MobileRegistrationClient registrationClient =
        MobileRegistrationClient(client: client);

    await expectLater(
      registrationClient.register(
        endpoint: _endpoint,
        device: _device,
        licenseKey: 'PHM-TEST',
        email: 'owner@example.test',
        password: 'password-for-test-only',
      ),
      throwsA(
        isA<MobileRegistrationException>().having(
          (error) => error.retryable,
          'retryable',
          isTrue,
        ),
      ),
    );
  });

  test('malformed success responses fail closed', () async {
    final _RecordingClient client = _RecordingClient(
      (http.BaseRequest request) =>
          http.Response('{"data":{"tenant":{}}}', 200, request: request),
    );
    final MobileRegistrationClient registrationClient =
        MobileRegistrationClient(client: client);

    await expectLater(
      registrationClient.register(
        endpoint: _endpoint,
        device: _device,
        licenseKey: 'PHM-TEST',
        email: 'owner@example.test',
        password: 'password-for-test-only',
      ),
      throwsA(isA<MobileRegistrationException>()),
    );
  });
}

final ServerEndpoint _endpoint = ServerEndpoint.fromInput(
  'https://darmaltoon.com',
  ServerEndpointKind.cloud,
);

final DeviceIdentity _device = const DeviceIdentity(
  installationId: 'install-1',
  platform: 'android',
  deviceName: 'Test phone',
  model: 'Test model',
  osVersion: 'Android test',
  appVersion: '0.1.0',
  buildNumber: '1',
);

final Map<String, Object?> _registrationResponse = <String, Object?>{
  'data': <String, Object?>{
    'tenant': <String, Object?>{
      'id': 'tenant-1',
      'name': 'Demo Pharmacy',
      'cloud_base_url': 'https://demo.darmaltoon.com',
    },
    'activation_id': 'activation-1',
    'device_id': 'install-1',
    'access_token': 'access-token',
    'access_expires_at': '2026-12-01T00:00:00Z',
    'offline_lease': <String, Object?>{
      'token': 'lease-token',
      'expires_at': '2027-01-01T00:00:00Z',
      'public_key': 'public-key',
    },
    'user': <String, Object?>{
      'id': 'user-1',
      'name': 'Pharmacist',
      'email': 'pharmacist@example.test',
      'permissions': <String>['pos.sell'],
    },
  },
};

class _RecordingClient extends http.BaseClient {
  _RecordingClient(Object responseOrHandler)
    : handler = _toHandler(responseOrHandler);

  final http.Response Function(http.BaseRequest request) handler;
  late http.BaseRequest request;
  Map<String, dynamic> body = <String, dynamic>{};

  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) async {
    this.request = request;
    if (request is http.Request && request.body.isNotEmpty) {
      body = jsonDecode(request.body) as Map<String, dynamic>;
    }
    final http.Response response = handler(request);
    return http.StreamedResponse(
      Stream<List<int>>.value(response.bodyBytes),
      response.statusCode,
      headers: response.headers,
      request: request,
    );
  }
}

http.Response Function(http.BaseRequest) _toHandler(Object responseOrHandler) {
  if (responseOrHandler is Map<String, Object?>) {
    return (_) => http.Response(jsonEncode(responseOrHandler), 200);
  }
  return responseOrHandler as http.Response Function(http.BaseRequest);
}
