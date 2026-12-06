import 'dart:async';
import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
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

abstract interface class MobileBranchScopeTransport {
  Future<MobileBranchScope> branchScope({
    required MobileRegistration registration,
  });
}

class HttpMobileSyncTransport
    implements MobileSyncTransport, MobileBranchScopeTransport {
  HttpMobileSyncTransport(
    this._client, {
    this.timeout = const Duration(seconds: 20),
  });

  final http.Client _client;
  final Duration timeout;

  @override
  Future<MobileBranchScope> branchScope({
    required MobileRegistration registration,
  }) async {
    final origin = registration.releasedProtocol
        ? ReleasedMobileProtocol.endpoint.uri
        : const RegisteredServerPolicy().requireCloud(registration);
    final data = await _request(
      method: 'GET',
      uri: origin.resolve('/api/v1/mobile/access/branch-scope'),
      registration: registration,
    );
    return MobileBranchScope.fromJson(data, registration);
  }

  /// Scope-bound read transport. Never materialize into the legacy DB.
  Future<SyncPullPage> pullBranchPreview({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String stream,
    String? cursor,
    int limit = 100,
  }) async {
    if (!scope.matches(registration) ||
        !{
          'branches',
          'stock_locations',
          'inventory',
          'branch_transfers',
          'medicines',
          'sales',
        }.contains(stream) ||
        limit < 1 ||
        limit > 250 ||
        (cursor != null && !_validBranchCursor(stream, cursor))) {
      throw const MobileSyncException('Invalid branch preview request.');
    }
    final origin = registration.releasedProtocol
        ? ReleasedMobileProtocol.endpoint.uri
        : const RegisteredServerPolicy().requireCloud(registration);
    final data = await _request(
      method: 'GET',
      uri: origin
          .resolve('/api/v1/mobile/sync/pull/$stream')
          .replace(queryParameters: {'limit': '$limit', 'cursor': ?cursor}),
      registration: registration,
      branchRevision: scope.revision,
    );
    if (data['scope_revision'] != scope.revision ||
        data['protocol'] != 'branch_sync_v1') {
      throw const MobileSyncException(
        'Branch scope changed or was not acknowledged.',
      );
    }
    final page = SyncPullPage.fromJson(data);
    if (page.stream != stream ||
        (page.nextCursor != null &&
            !_validBranchCursor(stream, page.nextCursor!)) ||
        (page.hasMore &&
            (page.nextCursor == null || page.nextCursor == cursor))) {
      throw const MobileSyncException('Invalid branch preview checkpoint.');
    }
    scope.assertPage(stream, page.data);
    return page;
  }

  Future<List<SyncPushResult>> pushBranchSales({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branch,
    required List<SyncOutboxEvent> events,
  }) async {
    _checkWorkspace(registration, scope, branch, 'pos.sell');
    final locations = scope.locationsFor(branch);
    if (events.isEmpty ||
        events.length > 25 ||
        events.map((e) => e.idempotencyKey).toSet().length != events.length ||
        events.any(
          (e) =>
              e.eventType != 'sale.completed' ||
              e.payload['idempotency_key'] != e.idempotencyKey ||
              e.payload['cashier_user_id'].toString() != scope.userId ||
              !locations.contains(e.payload['stock_location_id']),
        )) {
      throw const MobileSyncException(
        'Sale is outside the selected branch or original cashier.',
      );
    }
    final data = await _request(
      method: 'POST',
      uri: ReleasedMobileProtocol.endpoint.uri.resolve(
        '/api/v1/mobile/sync/push',
      ),
      registration: registration,
      branchRevision: scope.revision,
      body: {'events': events.map((e) => e.toApi()).toList()},
    );
    final raw = data['results'];
    if (raw is! List || raw.any((r) => r is! Map<String, dynamic>)) {
      throw const MobileSyncException('Invalid branch acknowledgements.');
    }
    final results = raw
        .map((r) => SyncPushResult.fromJson(r as Map<String, dynamic>))
        .toList();
    final keys = events.map((e) => e.idempotencyKey).toSet();
    if (results.length != keys.length ||
        results.map((r) => r.idempotencyKey).toSet().length != keys.length ||
        results.any(
          (r) =>
              !keys.contains(r.idempotencyKey) ||
              (r.accepted && r.serverId == null),
        )) {
      throw const MobileSyncException(
        'Incomplete or invalid branch acknowledgements.',
      );
    }
    return results;
  }

  void _checkWorkspace(
    MobileRegistration registration,
    MobileBranchScope scope,
    String branch,
    String permission,
  ) {
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !RegExp(
          r'^[0-9A-HJKMNP-TV-Z]{26}$',
          caseSensitive: false,
        ).hasMatch(branch) ||
        !scope.branches.containsKey(branch) ||
        scope.locationsFor(branch).isEmpty ||
        !scope.permissions.contains(permission)) {
      throw const MobileSyncException('Branch workspace permission denied.');
    }
  }

  Future<Map<String, dynamic>> branchFinancialReport({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branch,
    required String from,
    required String to,
  }) async {
    _checkWorkspace(registration, scope, branch, 'reports.view');
    final data = await _request(
      method: 'GET',
      uri: ReleasedMobileProtocol.endpoint.uri
          .resolve('/api/v1/mobile/branches/$branch/financial-report')
          .replace(queryParameters: {'from': from, 'to': to}),
      registration: registration,
      branchRevision: scope.revision,
    );
    if (data['branch_id'] != branch ||
        data['scope_revision'] != scope.revision ||
        data['from'] != from ||
        data['to'] != to ||
        data['total'] is! Map<String, dynamic> ||
        data['rows'] is! List ||
        (data['rows'] as List).any(
          (row) => row is! Map || row['branch_id'] != branch,
        )) {
      throw const MobileSyncException('Invalid branch financial report.');
    }
    return data;
  }

  Future<Map<String, dynamic>> branchTransferCommand({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branch,
    required String action,
    String? transfer,
    required Map<String, Object?> body,
  }) async {
    if (!{
          'request',
          'approve',
          'cancel',
          'dispatch',
          'receive',
        }.contains(action) ||
        (action == 'request' ? transfer != null : transfer == null) ||
        (transfer != null &&
            !RegExp(
              r'^[0-9A-HJKMNP-TV-Z]{26}$',
              caseSensitive: false,
            ).hasMatch(transfer)) ||
        body['action_key'] is! String ||
        (body['action_key'] as String).trim().isEmpty) {
      throw const MobileSyncException('Invalid branch transfer command.');
    }
    _checkWorkspace(
      registration,
      scope,
      branch,
      'transfers.${action == 'cancel' ? 'approve' : action}',
    );
    if (action == 'request' &&
        (!scope.locationsFor(branch).contains(body['source_location_id']) ||
            !scope.locations.containsKey(body['destination_location_id']))) {
      throw const MobileSyncException(
        'Transfer location outside branch scope.',
      );
    }
    final path =
        '/api/v1/mobile/branches/$branch/transfers${transfer == null ? '' : '/$transfer/$action'}';
    final data = await _request(
      method: 'POST',
      uri: ReleasedMobileProtocol.endpoint.uri.resolve(path),
      registration: registration,
      branchRevision: scope.revision,
      body: body,
    );
    if (data['branch_id'] != branch ||
        data['scope_revision'] != scope.revision ||
        data['id'] is! String ||
        data['status'] is! String ||
        (transfer != null && data['id'] != transfer)) {
      throw const MobileSyncException(
        'Invalid branch transfer response. Retry with the original action key.',
      );
    }
    return data;
  }

  // The server authenticates the signature and scope binding. The client
  // checks only the wire format; it does not possess the server HMAC key.
  bool _validBranchCursor(String stream, String cursor) {
    if (cursor.length > 1000) return false;
    final parts = cursor.split('.');
    if (parts.length != 3 || !RegExp(r'^[a-f0-9]{64}$').hasMatch(parts[2])) {
      return false;
    }
    return stream == 'branch_transfers'
        ? parts[0] == 'bt1' && RegExp(r'^[1-9][0-9]{0,17}$').hasMatch(parts[1])
        : parts[0] == 'bs1' && RegExp(r'^[A-Za-z0-9_-]+$').hasMatch(parts[1]);
  }

  @override
  Future<MobileRegistration> refreshSession({
    required ServerEndpoint endpoint,
    required MobileRegistration registration,
  }) async {
    if (registration.releasedProtocol) {
      try {
        return await ReleasedMobileProtocol().refresh(
          _client,
          registration,
          timeout,
        );
      } on ReleasedMobileFailure catch (error) {
        throw MobileSyncException(error.toString(), statusCode: error.status);
      } on Object {
        throw const MobileSyncException(
          'Released mobile verification could not be completed.',
        );
      }
    }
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
    String? branchRevision,
  }) async {
    try {
      final cloud = RegisteredServerPolicy.sameOrigin(
        uri,
        registration.releasedProtocol
            ? ReleasedMobileProtocol.endpoint.uri
            : const RegisteredServerPolicy().requireCloud(registration),
      );
      var token = registration.accessToken;
      if (branchRevision != null && !cloud) {
        throw const MobileSyncException(
          'Branch preview requires the registered cloud.',
        );
      }
      if (registration.releasedProtocol &&
          !ReleasedMobileProtocol.isAuthority(uri)) {
        throw const MobileSyncException(
          'Released credentials require the Darmaltoon cloud.',
        );
      }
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
        'X-Darmaltoon-Branch-Scope': ?branchRevision,
        if (body != null) 'Content-Type': 'application/json',
      };
      final request = http.Request(method, uri)..followRedirects = false;
      request.headers.addAll(headers);
      if (body != null) request.body = jsonEncode(body);
      final response = registration.releasedProtocol
          ? await ReleasedMobileProtocol.send(
              _client,
              method,
              uri,
              headers,
              body == null ? null : jsonEncode(body),
              timeout,
            )
          : await (() async {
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

      if (registration.releasedProtocol &&
          (response.statusCode == 401 || response.statusCode == 403)) {
        await ReleasedMobileProtocol().markDenied(registration);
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
