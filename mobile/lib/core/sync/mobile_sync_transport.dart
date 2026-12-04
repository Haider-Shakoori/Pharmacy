import 'dart:async';
import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/lan_access_verifier.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:http/http.dart' as http;

abstract interface class MobileSyncTransport {
  Future<MobileRegistration> refreshSession({
    required ServerEndpoint endpoint,
    required MobileRegistration registration,
  });

  Future<List<SyncPushResult>> push({
    required ServerEndpoint endpoint,
    required MobileRegistration registration,
    required List<SyncOutboxEvent> events,
  });

  Future<SyncPullPage> pull({
    required ServerEndpoint endpoint,
    required MobileRegistration registration,
    required String stream,
    required String? cursor,
    int limit = 100,
    bool replayBoundary = false,
  });
}

class HttpMobileSyncTransport implements MobileSyncTransport {
  HttpMobileSyncTransport(
    this._client, {
    this.timeout = const Duration(seconds: 20),
  });

  final http.Client _client;
  final Duration timeout;

  @override
  Future<MobileRegistration> refreshSession({
    required ServerEndpoint endpoint,
    required MobileRegistration registration,
  }) async {
    final Map<String, dynamic> data = await _request(
      method: 'POST',
      uri: endpoint.uri.resolve('/api/v1/mobile/session/refresh'),
      registration: registration,
    );

    return registration.withRefreshedSession(data);
  }

  @override
  Future<List<SyncPushResult>> push({
    required ServerEndpoint endpoint,
    required MobileRegistration registration,
    required List<SyncOutboxEvent> events,
  }) async {
    if (events.isEmpty || events.length > 25) {
      throw const MobileSyncException('Invalid synchronization batch size.');
    }
    if (events.map((event) => event.idempotencyKey).toSet().length !=
        events.length) {
      throw const MobileSyncException('Duplicate synchronization event keys.');
    }
    final Map<String, dynamic> data = await _request(
      method: 'POST',
      uri: endpoint.uri.resolve('/api/v1/mobile/sync/push'),
      registration: registration,
      body: <String, Object?>{
        'events': events
            .map((SyncOutboxEvent event) => event.toApi())
            .toList(growable: false),
      },
    );

    final Object? raw = data['results'];
    if (raw is! List || raw.any((item) => item is! Map)) {
      throw const MobileSyncException(
        'The pharmacy server returned invalid synchronization acknowledgements.',
      );
    }
    return raw
        .map((item) {
          return SyncPushResult.fromJson(
            Map<String, dynamic>.from(item as Map),
          );
        })
        .toList(growable: false);
  }

  @override
  Future<SyncPullPage> pull({
    required ServerEndpoint endpoint,
    required MobileRegistration registration,
    required String stream,
    required String? cursor,
    int limit = 100,
    bool replayBoundary = false,
  }) async {
    const allowedStreams = <String>{
      'medicines',
      'inventory',
      'customers',
      'suppliers',
      'purchase_orders',
      'stock_locations',
      'stock_movements',
      'daily_closings',
      'cashier_shifts',
      'sales',
      'purchase_invoices',
      'supplier_payments',
      'customer_settlements',
    };
    if (!allowedStreams.contains(stream)) {
      throw const MobileSyncException('Unsupported synchronization stream.');
    }
    if (limit < 1 || limit > 250) {
      throw const MobileSyncException('Invalid synchronization page size.');
    }
    if (cursor != null && (cursor.trim().isEmpty || cursor.length > 1000)) {
      throw const MobileSyncException('Invalid synchronization cursor.');
    }
    final Uri uri = endpoint.uri
        .resolve('/api/v1/mobile/sync/pull/$stream')
        .replace(
          queryParameters: <String, String>{
            'limit': limit.toString(),
            if (replayBoundary && cursor != null) 'replay_boundary': '1',
            if (cursor != null && cursor.isNotEmpty) 'cursor': cursor,
          },
        );

    final Map<String, dynamic> data = await _request(
      method: 'GET',
      uri: uri,
      registration: registration,
    );

    return SyncPullPage.fromJson(data);
  }

  Future<Map<String, dynamic>> _request({
    required String method,
    required Uri uri,
    required MobileRegistration registration,
    Map<String, Object?>? body,
  }) async {
    try {
      final cloud = RegisteredServerPolicy.sameOrigin(
        uri,
        const RegisteredServerPolicy().requireCloud(registration),
      );
      var token = registration.accessToken;
      if (!cloud) {
        final approved = await const LanAccessVerifier().origin(registration);
        if (approved == null ||
            !RegisteredServerPolicy.sameOrigin(uri, approved) ||
            !uri.path.startsWith('/api/v1/mobile/sync/')) {
          throw const MobileSyncException(
            'Authenticated synchronization requires the registered cloud or authorized LAN origin.',
          );
        }
        token = registration.lanAccessToken!;
      }
      final headers = <String, String>{
        'Accept': 'application/json',
        'Authorization': 'Bearer $token',
        if (body != null) 'Content-Type': 'application/json',
      };
      final request = http.Request(method, uri)..followRedirects = false;
      request.headers.addAll(headers);
      if (body != null) request.body = jsonEncode(body);
      final response = await (() async {
        final streamed = await _client.send(request);
        return http.Response.fromStream(streamed);
      })().timeout(timeout);
      if (response.statusCode >= 300 && response.statusCode < 400) {
        throw const MobileSyncException(
          'The pharmacy server redirected an authenticated request.',
        );
      }

      final Object? decoded = response.body.isEmpty
          ? <String, dynamic>{}
          : jsonDecode(response.body);
      if (decoded is! Map<String, dynamic>) {
        throw const MobileSyncException(
          'The pharmacy server returned an invalid response.',
        );
      }
      final Map<String, dynamic> payload = decoded;

      if (response.statusCode >= 200 && response.statusCode < 300) {
        final Object? data = payload['data'];
        if (data is Map<String, dynamic>) {
          return data;
        }
        if (data is Map) {
          return Map<String, dynamic>.from(data);
        }

        throw const MobileSyncException(
          'The pharmacy server returned an invalid synchronization response.',
        );
      }

      throw MobileSyncException(
        _errorMessage(payload) ??
            'Synchronization failed with status ${response.statusCode}.',
        statusCode: response.statusCode,
      );
    } on MobileSyncException {
      rethrow;
    } on TimeoutException {
      throw const MobileSyncException(
        'The pharmacy server did not respond in time.',
      );
    } on FormatException {
      throw const MobileSyncException(
        'The pharmacy server returned an invalid response.',
      );
    } on Object {
      throw const MobileSyncException(
        'The pharmacy server could not be reached.',
      );
    }
  }

  String? _errorMessage(Map<String, dynamic> payload) {
    final Object? errors = payload['errors'];
    if (errors is Map) {
      for (final Object? value in errors.values) {
        if (value is List && value.isNotEmpty) {
          return value.first.toString();
        }
      }
    }

    return payload['message']?.toString();
  }
}
