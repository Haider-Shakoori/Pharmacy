import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:http/http.dart' as http;

/// Retain the exact intent across an ambiguous response. No automatic retry,
/// offline commit, queue or local transaction creation occurs in this client.
class OnlineCheckoutIntent {
  OnlineCheckoutIntent(Map<String, Object?> input)
    : body = jsonEncode(input),
      key = input['idempotency_key'] as String,
      branchId = input['branch_id'] as String,
      locationId = input['stock_location_id'] as String {
    if (!RegExp(
      r'^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
    ).hasMatch(key)) {
      throw const FormatException('A stable checkout UUID is required.');
    }
  }

  final String body;
  final String key;
  final String branchId;
  final String locationId;
}

class OnlineCommandIntent {
  OnlineCommandIntent(Map<String, Object?> input)
    : body = jsonEncode(input),
      key = input['idempotency_key'] as String,
      branchId = input['branch_id'] as String,
      locationId = input['stock_location_id'] as String,
      eventType = input['event_type'] as String {
    if (!RegExp(
      r'^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$',
    ).hasMatch(key) || !allowedTypes.contains(eventType)) {
      throw const FormatException('Invalid online command identity.');
    }
  }

  static const allowedTypes = {
    'connected.purchase.receive.v1',
    'mobile.branch.inventory.adjust',
    'mobile.branch.sale.return',
    'connected.branch.transfer.request.v1',
    'connected.branch.transfer.transition.v1',
    'connected.expense.post.v1',
    'connected.expense.reverse.v1',
    'mobile.branch.closing.transition',
  };

  final String body;
  final String key;
  final String branchId;
  final String locationId;
  final String eventType;
}

class OnlineMobileClient {
  OnlineMobileClient({
    required this.registration,
    required this.protocol,
    required http.Client client,
    this.timeout = const Duration(seconds: 20),
  }) : _client = client;

  final MobileRegistration registration;
  final ReleasedMobileProtocol protocol;
  final http.Client _client;
  final Duration timeout;
  bool _submitting = false;

  Future<Map<String, dynamic>> _request(
    String method,
    String path, {
    Map<String, String>? query,
    String? revision,
    String? body,
  }) async {
    await protocol.verifyOnlineRegistration(registration);
    if (revision != null && !RegExp(r'^[0-9a-f]{64}$').hasMatch(revision)) {
      throw const FormatException('Current branch scope is required.');
    }
    final uri = ReleasedMobileProtocol.endpoint.uri
        .resolve('/api/v2/mobile/online/$path')
        .replace(queryParameters: query);
    final response = await ReleasedMobileProtocol.send(
      _client,
      method,
      uri,
      {
        'Accept': 'application/json',
        'Authorization': 'Bearer ${registration.accessToken}',
        if (revision != null) 'X-Darmaltoon-Branch-Scope': revision,
        if (body != null) 'Content-Type': 'application/json',
      },
      body,
      timeout,
    );
    if (response.statusCode == 401) {
      await protocol.markDenied(registration);
    }
    if (response.statusCode != 200) {
      throw MobileSyncException(
        'Online operation was not confirmed.',
        statusCode: response.statusCode,
      );
    }
    final raw = jsonDecode(response.body);
    if (raw is! Map<String, dynamic> || raw['data'] is! Map<String, dynamic>) {
      throw const FormatException('Invalid online operation response.');
    }
    return raw['data'] as Map<String, dynamic>;
  }

  Future<Map<String, dynamic>> scope() async {
    final result = await _request('GET', 'access/branch-scope');
    _identity(result);
    return result;
  }

  Future<Map<String, dynamic>> catalog({
    required String branch,
    required String location,
    required String revision,
    required String search,
    bool customers = false,
  }) async {
    final result = await _request(
      'GET',
      customers ? 'pos/customers' : 'pos/catalog',
      query: {'branch_id': branch, 'stock_location_id': location, 'q': search},
      revision: revision,
    );
    _scope(result, branch, location, revision);
    return result;
  }

  Future<Map<String, dynamic>> workspace({
    required String kind,
    required String branch,
    required String location,
    required String revision,
    String search = '',
  }) async {
    if (!['stock', 'finance', 'transfers'].contains(kind)) {
      throw const FormatException('Unsupported online workspace.');
    }
    final result = await _request(
      'GET',
      'workspace/$kind',
      query: {
        'branch_id': branch,
        'stock_location_id': location,
        if (kind == 'stock') 'q': search,
      },
      revision: revision,
    );
    _scope(result, branch, location, revision);
    if (result['read_only'] != true) {
      throw const FormatException('Expected read-only workspace.');
    }
    return result;
  }

  Future<Map<String, dynamic>> report({
    required String kind,
    required String branch,
    required String location,
    required String revision,
    required String from,
    required String to,
    String? after,
  }) async {
    if (![
      'sales',
      'returns',
      'purchases',
      'movements',
      'finance',
    ].contains(kind)) {
      throw const FormatException('Unsupported online report.');
    }
    final result = await _request(
      'GET',
      kind == 'finance' ? 'reports/finance' : 'reports/detail',
      query: {
        'branch_id': branch,
        'stock_location_id': location,
        'from': from,
        'to': to,
        if (kind != 'finance') 'kind': kind,
        if (kind != 'finance' && after != null) 'after': after,
      },
      revision: revision,
    );
    _scope(result, branch, location, revision);
    return result;
  }

  /// Recovery is a read of the original command receipt, not a second write.
  Future<Map<String, dynamic>> command(
    OnlineCommandIntent intent,
    String revision, {
    bool receiptOnly = false,
  }) async {
    final result = await _request(
      'POST',
      receiptOnly ? 'commands/receipt' : 'commands/submit',
      revision: revision,
      body: intent.body,
    );
    _scope(result, intent.branchId, intent.locationId, revision);
    if (result['activation_id'] != registration.activationId ||
        result['event_type'] != intent.eventType ||
        result['idempotency_key'] != intent.key ||
        (result['status'] != 'accepted' &&
            !(receiptOnly && result['status'] == 'unconfirmed')) ||
        (result['status'] == 'accepted' &&
            (result['server_id'] is! String ||
                (result['server_id'] as String).isEmpty))) {
      throw const FormatException('Online command remains unconfirmed.');
    }
    return result;
  }

  Future<Map<String, dynamic>> checkout(
    OnlineCheckoutIntent intent,
    String revision,
  ) async {
    if (_submitting) {
      throw const FormatException('Checkout is already in progress.');
    }
    _submitting = true;
    try {
      final result = await _request(
        'POST',
        'pos/checkout',
        revision: revision,
        body: intent.body,
      );
      return _accepted(result, intent, revision);
    } finally {
      _submitting = false;
    }
  }

  Future<Map<String, dynamic>> recover(
    OnlineCheckoutIntent intent,
    String revision,
  ) async {
    final result = await _request(
      'GET',
      'pos/recover',
      revision: revision,
      query: {
        'branch_id': intent.branchId,
        'stock_location_id': intent.locationId,
        'idempotency_key': intent.key,
      },
    );
    if (result['status'] == 'cancelled') {
      return _cancelled(result, intent, revision);
    }
    if (result['status'] == 'unconfirmed' &&
        result['idempotency_key'] == intent.key) {
      return result;
    }
    return _accepted(result, intent, revision);
  }

  Future<Map<String, dynamic>> cancel(
    OnlineCheckoutIntent intent,
    String revision,
  ) async {
    final result = await _request(
      'POST',
      'pos/cancel',
      revision: revision,
      body: jsonEncode({
        'branch_id': intent.branchId,
        'stock_location_id': intent.locationId,
        'idempotency_key': intent.key,
      }),
    );
    if (result['status'] == 'cancelled') {
      return _cancelled(result, intent, revision);
    }
    return _accepted(result, intent, revision);
  }

  Map<String, dynamic> _cancelled(
    Map<String, dynamic> result,
    OnlineCheckoutIntent intent,
    String revision,
  ) {
    _scope(result, intent.branchId, intent.locationId, revision);
    if (result['status'] != 'cancelled' ||
        result['activation_id'] != registration.activationId ||
        result['idempotency_key'] != intent.key) {
      throw const FormatException('Cancellation remains unconfirmed.');
    }
    return result;
  }

  Map<String, dynamic> _accepted(
    Map<String, dynamic> result,
    OnlineCheckoutIntent intent,
    String revision,
  ) {
    final receipt = result['receipt'];
    if (result['status'] != 'accepted' ||
        result['idempotency_key'] != intent.key ||
        receipt is! Map<String, dynamic> ||
        receipt['idempotency_key'] !=
            'online_mobile_checkout_v1:${intent.key.toLowerCase()}' ||
        receipt['sale_id'] is! String ||
        (receipt['sale_id'] as String).isEmpty ||
        receipt['currency'] != 'AFN') {
      throw const FormatException('Checkout remains unconfirmed.');
    }
    _scope(receipt, intent.branchId, intent.locationId, revision);
    return receipt;
  }

  void _identity(Map<String, dynamic> value) {
    if (value['tenant_id'] != registration.tenantId ||
        value['user_id'].toString() != registration.userId) {
      throw const FormatException('Online response identity mismatch.');
    }
  }

  void _scope(
    Map<String, dynamic> value,
    String branch,
    String location,
    String revision,
  ) {
    _identity(value);
    if (value['branch_id'] != branch ||
        value['stock_location_id'] != location ||
        value['scope_revision'] != revision) {
      throw const FormatException('Online response branch mismatch.');
    }
  }
}
