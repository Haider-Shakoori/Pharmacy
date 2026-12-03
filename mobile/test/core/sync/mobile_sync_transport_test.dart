import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;

void main() {
  test(
    'refresh sends the registered access token and preserves tenant scope',
    () async {
      final RecordingClient client = RecordingClient((request) {
        expect(request.method, 'POST');
        expect(request.url.path, '/api/v1/mobile/session/refresh');
        expect(request.headers['authorization'], 'Bearer access-old');
        return _response(<String, Object?>{
          'data': <String, Object?>{
            'access_token': 'access-new',
            'access_expires_at': '2026-12-04T00:00:00Z',
            'offline_lease': <String, Object?>{
              'token': 'lease-new',
              'expires_at': '2026-12-10T00:00:00Z',
            },
          },
        });
      });

      final MobileRegistration refreshed = await HttpMobileSyncTransport(client)
          .refreshSession(endpoint: _endpoint, registration: _registration);

      expect(refreshed.tenantId, _registration.tenantId);
      expect(refreshed.userId, _registration.userId);
      expect(refreshed.accessToken, 'access-new');
      expect(refreshed.leaseToken, 'lease-new');
    },
  );

  test(
    'pull uses the supported stream, cursor, limit, and bearer token',
    () async {
      final RecordingClient client = RecordingClient((request) {
        expect(request.method, 'GET');
        expect(request.url.path, '/api/v1/mobile/sync/pull/inventory');
        expect(request.url.queryParameters, <String, String>{
          'limit': '25',
          'cursor': 'cursor-1',
        });
        expect(request.headers['authorization'], 'Bearer access-old');
        return _response(<String, Object?>{
          'data': <String, Object?>{
            'stream': 'inventory',
            'data': <Object?>[],
            'has_more': false,
            'next_cursor': null,
          },
        });
      });

      final SyncPullPage page = await HttpMobileSyncTransport(client).pull(
        endpoint: _endpoint,
        registration: _registration,
        stream: 'inventory',
        cursor: 'cursor-1',
        limit: 25,
      );

      expect(page.stream, 'inventory');
      expect(page.data, isEmpty);
    },
  );

  test(
    'push rejects duplicate idempotency keys before making a request',
    () async {
      final RecordingClient client = RecordingClient((request) {
        fail('duplicate events must not reach the server');
      });
      final SyncOutboxEvent event = const SyncOutboxEvent(
        idempotencyKey: 'same-key',
        aggregateId: 'medicine-1',
        eventType: 'medicine.updated',
        payload: <String, dynamic>{'name': 'A'},
      );

      await expectLater(
        HttpMobileSyncTransport(client).push(
          endpoint: _endpoint,
          registration: _registration,
          events: <SyncOutboxEvent>[event, event],
        ),
        throwsA(isA<MobileSyncException>()),
      );
    },
  );
}

final ServerEndpoint _endpoint = ServerEndpoint.fromInput(
  'https://darmaltoon.com',
  ServerEndpointKind.cloud,
);

final MobileRegistration _registration = MobileRegistration(
  tenantId: 'tenant-1',
  tenantName: 'Darmaltoon Pharmacy',
  activationId: 'activation-1',
  deviceId: 'device-1',
  accessToken: 'access-old',
  accessExpiresAt: DateTime.utc(2026, 12, 4),
  leaseToken: 'lease-old',
  leaseExpiresAt: DateTime.utc(2026, 12, 10),
  userId: 'user-1',
  userName: 'Pharmacist',
  userEmail: 'pharmacist@example.test',
  permissions: <String>['inventory.read'],
);

http.Response _response(Map<String, Object?> body) {
  return http.Response(
    jsonEncode(body),
    200,
    headers: <String, String>{'content-type': 'application/json'},
  );
}

class RecordingClient extends http.BaseClient {
  RecordingClient(this.handler);

  final http.Response Function(http.Request request) handler;

  @override
  Future<http.StreamedResponse> send(http.BaseRequest request) async {
    final http.Request concrete = request is http.Request
        ? request
        : throw StateError('Expected an HTTP request.');
    final http.Response response = handler(concrete);
    return http.StreamedResponse(
      Stream<List<int>>.value(response.bodyBytes),
      response.statusCode,
      headers: response.headers,
      request: concrete,
    );
  }
}
