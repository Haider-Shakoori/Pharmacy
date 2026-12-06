import 'dart:async';
import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command.dart';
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
    final origin = const RegisteredServerPolicy().requireCloud(registration);
    final data = await _request(
      method: 'GET',
      uri: origin.resolve('/api/v1/mobile/access/branch-scope'),
      registration: registration,
    );
    return MobileBranchScope.fromJson(data, registration);
  }

  /// Only for a separate online preview. Never materialize into the legacy DB.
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
          'medicines',
          'stock_locations',
          'inventory',
          'branch_transfers',
        }.contains(stream) ||
        limit < 1 ||
        limit > 250 ||
        (cursor != null && !_validBranchCursor(stream, cursor))) {
      throw const MobileSyncException('Invalid branch preview request.');
    }
    final origin = const RegisteredServerPolicy().requireCloud(registration);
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

  /// Extended mutations use the same released, scope-bound HTTPS endpoint.
  /// The server remains responsible for checking exact persisted references,
  /// transaction state, permissions and idempotency.
  Future<SyncPushResult> pushBranchCommand({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required MobileBranchCommand command,
  }) async {
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration)) {
      throw const MobileSyncException('Released branch command authority required.');
    }
    final checked = MobileBranchCommand.fromRecord(command.toRecord(), scope);
    final data = await _request(
      method: 'POST',
      uri: ReleasedMobileProtocol.endpoint.uri.resolve('/api/v1/mobile/sync/push'),
      registration: registration,
      branchRevision: scope.revision,
      body: {'events': [checked.toEvent().toApi()]},
    );
    final raw = data['results'];
    if (raw is! List || raw.length != 1 || raw.single is! Map<String, dynamic>) {
      throw const MobileSyncException('Invalid branch command acknowledgement.');
    }
    final result = SyncPushResult.fromJson(raw.single as Map<String, dynamic>);
    if (result.idempotencyKey != checked.key ||
        (result.accepted && (result.serverId == null || result.serverId!.isEmpty))) {
      throw const MobileSyncException('Original branch command confirmation unavailable.');
    }
    return result;
  }

  Future<List<SyncPushResult>> pushBranchSales({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    required List<SyncOutboxEvent> events,
  }) async {
    final locations = scope.locationsFor(branchId);
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !scope.permissions.contains('pos.sell') ||
        events.isEmpty ||
        events.length > 25 ||
        events.map((e) => e.idempotencyKey).toSet().length != events.length ||
        events.any(
          (event) =>
              event.eventType != 'sale.completed' ||
              event.payload['idempotency_key'] != event.idempotencyKey ||
              event.payload['cashier_user_id'].toString() !=
                  registration.userId ||
              !locations.contains(event.payload['stock_location_id']),
        )) {
      throw const MobileSyncException('Invalid scoped sale batch.');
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
    if (raw is! List || raw.any((item) => item is! Map<String, dynamic>)) {
      throw const MobileSyncException('Invalid branch sale acknowledgements.');
    }
    final results = raw
        .cast<Map<String, dynamic>>()
        .map(SyncPushResult.fromJson)
        .toList();
    final keys = events.map((e) => e.idempotencyKey).toSet();
    if (results.length != keys.length ||
        results.map((e) => e.idempotencyKey).toSet().length != keys.length ||
        results.any(
          (e) =>
              !keys.contains(e.idempotencyKey) ||
              (e.accepted && e.serverId == null),
        )) {
      throw const MobileSyncException(
        'Incomplete or unexpected branch sale acknowledgements.',
      );
    }
    return results;
  }

  Future<Map<String, dynamic>> branchReferences({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    required String locationId,
    required String kind,
    String? id,
    String? after,
    String? query,
  }) async {
    final allowed = switch (kind) {
      'suppliers' => scope.permissions.contains('purchases.manage'),
      'medicines' => scope.permissions.any({'purchases.manage','pos.sell'}.contains),
      'customers' => scope.permissions.contains('pos.sell'),
      'orders' => scope.permissions.any({'purchases.manage','purchases.approve','inventory.manage'}.contains),
      'receipts' => scope.permissions.any({'purchases.manage','inventory.manage'}.contains),
      'invoices' => scope.permissions.contains('purchases.manage'),
      'sales' => scope.permissions.contains('returns.manage') ||
          scope.permissions.containsAll({'customers.manage','pos.sell'}),
      'batches' => scope.permissions.contains('inventory.adjust'),
      _ => false,
    };
    final ulid = RegExp(r'^[0-9A-HJKMNP-TV-Z]{26}
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    required String from,
    required String to,
  }) async {
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !scope.permissions.contains('reports.view') ||
        scope.locationsFor(branchId).isEmpty ||
        !RegExp(
          r'^[0-9A-HJKMNP-TV-Z]{26}$',
          caseSensitive: false,
        ).hasMatch(branchId)) {
      throw const MobileSyncException(
        'Branch financial report permission denied.',
      );
    }
    final data = await _request(
      method: 'GET',
      uri: ReleasedMobileProtocol.endpoint.uri
          .resolve('/api/v1/mobile/branches/$branchId/financial-report')
          .replace(queryParameters: {'from': from, 'to': to}),
      registration: registration,
      branchRevision: scope.revision,
    );
    final rows = data['rows'];
    if (data['branch_id'] != branchId ||
        data['scope_revision'] != scope.revision ||
        data['from'] != from ||
        data['to'] != to ||
        rows is! List ||
        rows.length != 1 ||
        rows.single is! Map ||
        rows.single['branch_id'] != branchId ||
        data['total'] is! Map<String, dynamic>) {
      throw const MobileSyncException(
        'Invalid branch financial report response.',
      );
    }
    return data;
  }

  Future<Map<String, dynamic>> branchTransfer({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    String? transferId,
    String? action,
    required Map<String, Object?> command,
  }) async {
    final selected = scope.locationsFor(branchId);
    final idPattern = RegExp(r'^[0-9A-HJKMNP-TV-Z]{26}$', caseSensitive: false);
    final permission = action == null
        ? 'request'
        : action == 'cancel'
        ? 'approve'
        : action;
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !scope.permissions.contains('transfers.$permission') ||
        selected.isEmpty ||
        !idPattern.hasMatch(branchId) ||
        (command['action_key'] is! String) ||
        (command['action_key'] as String).isEmpty ||
        (action == null &&
            (transferId != null ||
                !selected.contains(command['source_location_id']) ||
                !scope.locations.containsKey(
                  command['destination_location_id'],
                ))) ||
        (action != null &&
            (!{'approve', 'cancel', 'dispatch', 'receive'}.contains(action) ||
                transferId == null ||
                !idPattern.hasMatch(transferId)))) {
      throw const MobileSyncException('Branch transfer permission denied.');
    }
    final suffix = action == null ? '' : '/$transferId/$action';
    final data = await _request(
      method: 'POST',
      uri: ReleasedMobileProtocol.endpoint.uri.resolve(
        '/api/v1/mobile/branches/$branchId/transfers$suffix',
      ),
      registration: registration,
      branchRevision: scope.revision,
      body: command,
    );
    if (data['branch_id'] != branchId ||
        data['scope_revision'] != scope.revision ||
        data['id'] is! String ||
        !idPattern.hasMatch(data['id'] as String) ||
        (transferId != null && data['id'] != transferId) ||
        data['status'] is! String) {
      throw const MobileSyncException(
        'Invalid branch transfer response; reconcile using the original action key.',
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
        const RegisteredServerPolicy().requireCloud(registration),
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
, caseSensitive: false);
    if (!registration.releasedProtocol || !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) || !allowed ||
        !ulid.hasMatch(branchId) || !scope.locationsFor(branchId).contains(locationId) ||
        (id != null && !ulid.hasMatch(id)) ||
        (after != null && !ulid.hasMatch(after)) ||
        (id != null && after != null)) {
      throw const MobileSyncException('Branch reference access denied.');
    }
    final data = await _request(
      method:'GET',
      uri: ReleasedMobileProtocol.endpoint.uri.resolve(
        '/api/v1/mobile/branches/$branchId/references/$kind',
      ).replace(queryParameters:{
        'location':locationId,
        if(id!=null)'id':id,
        if(after!=null)'after':after,
        if(query!=null && query.trim().isNotEmpty)'q':query.trim(),
      }),
      registration:registration,
      branchRevision:scope.revision,
    );
    final rows=data['rows'], next=data['next'], businessDate=data['business_date'];
    if(data['branch_id']!=branchId || data['location_id']!=locationId ||
       data['scope_revision']!=scope.revision || data['kind']!=kind ||
       businessDate is! String || !RegExp(r'^\d{4}-\d{2}-\d{2}
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    required String from,
    required String to,
  }) async {
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !scope.permissions.contains('reports.view') ||
        scope.locationsFor(branchId).isEmpty ||
        !RegExp(
          r'^[0-9A-HJKMNP-TV-Z]{26}$',
          caseSensitive: false,
        ).hasMatch(branchId)) {
      throw const MobileSyncException(
        'Branch financial report permission denied.',
      );
    }
    final data = await _request(
      method: 'GET',
      uri: ReleasedMobileProtocol.endpoint.uri
          .resolve('/api/v1/mobile/branches/$branchId/financial-report')
          .replace(queryParameters: {'from': from, 'to': to}),
      registration: registration,
      branchRevision: scope.revision,
    );
    final rows = data['rows'];
    if (data['branch_id'] != branchId ||
        data['scope_revision'] != scope.revision ||
        data['from'] != from ||
        data['to'] != to ||
        rows is! List ||
        rows.length != 1 ||
        rows.single is! Map ||
        rows.single['branch_id'] != branchId ||
        data['total'] is! Map<String, dynamic>) {
      throw const MobileSyncException(
        'Invalid branch financial report response.',
      );
    }
    return data;
  }

  Future<Map<String, dynamic>> branchTransfer({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    String? transferId,
    String? action,
    required Map<String, Object?> command,
  }) async {
    final selected = scope.locationsFor(branchId);
    final idPattern = RegExp(r'^[0-9A-HJKMNP-TV-Z]{26}$', caseSensitive: false);
    final permission = action == null
        ? 'request'
        : action == 'cancel'
        ? 'approve'
        : action;
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !scope.permissions.contains('transfers.$permission') ||
        selected.isEmpty ||
        !idPattern.hasMatch(branchId) ||
        (command['action_key'] is! String) ||
        (command['action_key'] as String).isEmpty ||
        (action == null &&
            (transferId != null ||
                !selected.contains(command['source_location_id']) ||
                !scope.locations.containsKey(
                  command['destination_location_id'],
                ))) ||
        (action != null &&
            (!{'approve', 'cancel', 'dispatch', 'receive'}.contains(action) ||
                transferId == null ||
                !idPattern.hasMatch(transferId)))) {
      throw const MobileSyncException('Branch transfer permission denied.');
    }
    final suffix = action == null ? '' : '/$transferId/$action';
    final data = await _request(
      method: 'POST',
      uri: ReleasedMobileProtocol.endpoint.uri.resolve(
        '/api/v1/mobile/branches/$branchId/transfers$suffix',
      ),
      registration: registration,
      branchRevision: scope.revision,
      body: command,
    );
    if (data['branch_id'] != branchId ||
        data['scope_revision'] != scope.revision ||
        data['id'] is! String ||
        !idPattern.hasMatch(data['id'] as String) ||
        (transferId != null && data['id'] != transferId) ||
        data['status'] is! String) {
      throw const MobileSyncException(
        'Invalid branch transfer response; reconcile using the original action key.',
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
        const RegisteredServerPolicy().requireCloud(registration),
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
).hasMatch(businessDate) ||
       rows is! List || rows.length>50 ||
       (next!=null && (next is! String || !ulid.hasMatch(next) || next==after || rows.isEmpty)) ||
       (id!=null && (rows.length>1 || next!=null))) {
      throw const MobileSyncException('Invalid branch reference response.');
    }
    final seen=<String>{};
    for(final row in rows){
      if(row is! Map<String,dynamic> || row['id'] is! String ||
        !ulid.hasMatch(row['id'] as String) || !seen.add(row['id'] as String) ||
        (id!=null && row['id']!=id) ||
        (!{'suppliers','medicines','customers'}.contains(kind) && row['stock_location_id']!=locationId) ||
        (kind=='batches' && row['branch_id']!=branchId)){
        throw const MobileSyncException('Foreign or malformed branch reference.');
      }
      if(row.containsKey('lines')){
        final lines=row['lines'];
        final parent=kind=='orders'?'purchase_order_id':'sale_id';
        if(id==null || !{'orders','sales'}.contains(kind) || lines is! List || lines.length>250 ||
          lines.any((line)=>line is! Map<String,dynamic> || line[parent]!=id ||
            line['id'] is! String || !ulid.hasMatch(line['id'] as String))){
          throw const MobileSyncException('Invalid branch reference details.');
        }
      }
    }
    return data;
  }

  Future<Map<String, dynamic>> branchFinancialReport({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    required String from,
    required String to,
  }) async {
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !scope.permissions.contains('reports.view') ||
        scope.locationsFor(branchId).isEmpty ||
        !RegExp(
          r'^[0-9A-HJKMNP-TV-Z]{26}$',
          caseSensitive: false,
        ).hasMatch(branchId)) {
      throw const MobileSyncException(
        'Branch financial report permission denied.',
      );
    }
    final data = await _request(
      method: 'GET',
      uri: ReleasedMobileProtocol.endpoint.uri
          .resolve('/api/v1/mobile/branches/$branchId/financial-report')
          .replace(queryParameters: {'from': from, 'to': to}),
      registration: registration,
      branchRevision: scope.revision,
    );
    final rows = data['rows'];
    if (data['branch_id'] != branchId ||
        data['scope_revision'] != scope.revision ||
        data['from'] != from ||
        data['to'] != to ||
        rows is! List ||
        rows.length != 1 ||
        rows.single is! Map ||
        rows.single['branch_id'] != branchId ||
        data['total'] is! Map<String, dynamic>) {
      throw const MobileSyncException(
        'Invalid branch financial report response.',
      );
    }
    return data;
  }

  Future<Map<String, dynamic>> branchTransfer({
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required String branchId,
    String? transferId,
    String? action,
    required Map<String, Object?> command,
  }) async {
    final selected = scope.locationsFor(branchId);
    final idPattern = RegExp(r'^[0-9A-HJKMNP-TV-Z]{26}$', caseSensitive: false);
    final permission = action == null
        ? 'request'
        : action == 'cancel'
        ? 'approve'
        : action;
    if (!registration.releasedProtocol ||
        !scope.matches(registration) ||
        !scope.hasCurrentPermissions(registration) ||
        !scope.permissions.contains('transfers.$permission') ||
        selected.isEmpty ||
        !idPattern.hasMatch(branchId) ||
        (command['action_key'] is! String) ||
        (command['action_key'] as String).isEmpty ||
        (action == null &&
            (transferId != null ||
                !selected.contains(command['source_location_id']) ||
                !scope.locations.containsKey(
                  command['destination_location_id'],
                ))) ||
        (action != null &&
            (!{'approve', 'cancel', 'dispatch', 'receive'}.contains(action) ||
                transferId == null ||
                !idPattern.hasMatch(transferId)))) {
      throw const MobileSyncException('Branch transfer permission denied.');
    }
    final suffix = action == null ? '' : '/$transferId/$action';
    final data = await _request(
      method: 'POST',
      uri: ReleasedMobileProtocol.endpoint.uri.resolve(
        '/api/v1/mobile/branches/$branchId/transfers$suffix',
      ),
      registration: registration,
      branchRevision: scope.revision,
      body: command,
    );
    if (data['branch_id'] != branchId ||
        data['scope_revision'] != scope.revision ||
        data['id'] is! String ||
        !idPattern.hasMatch(data['id'] as String) ||
        (transferId != null && data['id'] != transferId) ||
        data['status'] is! String) {
      throw const MobileSyncException(
        'Invalid branch transfer response; reconcile using the original action key.',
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
        const RegisteredServerPolicy().requireCloud(registration),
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
