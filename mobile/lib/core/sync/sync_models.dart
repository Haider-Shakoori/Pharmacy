import 'dart:convert';

class SyncOutboxEvent {
  const SyncOutboxEvent({
    required this.idempotencyKey,
    required this.aggregateId,
    required this.eventType,
    required this.payload,
  });

  factory SyncOutboxEvent.fromRow({
    required String idempotencyKey,
    required String aggregateId,
    required String eventType,
    required String payloadJson,
  }) {
    final Object? decoded = jsonDecode(payloadJson);
    if (decoded is! Map<String, dynamic>) {
      throw const FormatException('Invalid synchronization outbox payload.');
    }

    if (idempotencyKey.trim().isEmpty ||
        aggregateId.trim().isEmpty ||
        eventType.trim().isEmpty) {
      throw const FormatException('Invalid synchronization outbox identity.');
    }

    return SyncOutboxEvent(
      idempotencyKey: idempotencyKey,
      aggregateId: aggregateId,
      eventType: eventType,
      payload: decoded,
    );
  }

  final String idempotencyKey;
  final String aggregateId;
  final String eventType;
  final Map<String, dynamic> payload;

  Map<String, Object?> toApi() {
    return <String, Object?>{
      'idempotency_key': idempotencyKey,
      'event_type':
          eventType == 'sale.completed' &&
              payload.containsKey('walk_in_adjustment_v1')
          ? 'sale.walk_in_adjusted.v1'
          : eventType,
      'payload': payload,
    };
  }
}

/// Sends an ordered batch as individual, independently authorized transactions.
Future<List<SyncPushResult>> sendScopedSaleEvents(
  List<SyncOutboxEvent> events,
  Future<Map<String, dynamic>> Function(SyncOutboxEvent) send,
) async {
  final results = <SyncPushResult>[];
  for (final event in events) {
    final response = await send(event);
    final raw = response['results'];
    if (raw is! List ||
        raw.length != 1 ||
        raw.single is! Map<String, dynamic>) {
      throw const FormatException('Invalid scoped sale acknowledgement.');
    }
    final result = SyncPushResult.fromJson(raw.single as Map<String, dynamic>);
    if (result.idempotencyKey != event.idempotencyKey ||
        (result.accepted && result.serverId == null)) {
      throw const FormatException('Unexpected scoped sale acknowledgement.');
    }
    results.add(result);
  }
  return results;
}

class SyncPushResult {
  const SyncPushResult({
    required this.idempotencyKey,
    required this.status,
    this.serverId,
    this.code,
    this.message,
    this.retryable = false,
  });

  factory SyncPushResult.fromJson(Map<String, dynamic> json) {
    final key = json['idempotency_key'];
    final status = json['status'];
    final retryable = json['retryable'];
    final serverId = json['server_id'];
    if (key is! String ||
        key.trim().isEmpty ||
        status is! String ||
        (status != 'accepted' && status != 'rejected') ||
        (retryable != null && retryable is! bool) ||
        (serverId != null &&
            !((serverId is String && serverId.trim().isNotEmpty) ||
                (serverId is int && serverId > 0)))) {
      throw const FormatException('Invalid synchronization acknowledgement.');
    }
    return SyncPushResult(
      idempotencyKey: key,
      status: status,
      serverId: serverId?.toString(),
      code: json['code']?.toString(),
      message: json['message']?.toString(),
      retryable: retryable == true,
    );
  }

  final String idempotencyKey;
  final String status;
  final String? serverId;
  final String? code;
  final String? message;
  final bool retryable;

  bool get accepted => status == 'accepted';
}

class SyncPullPage {
  const SyncPullPage({
    required this.stream,
    required this.data,
    required this.nextCursor,
    required this.hasMore,
  });

  factory SyncPullPage.fromJson(Map<String, dynamic> json) {
    final stream = json['stream'];
    final raw = json['data'];
    final hasMore = json['has_more'];
    final nextCursor = json['next_cursor'];

    // A malformed page must never advance the local checkpoint. Otherwise
    // stock or purchase-order rows could be silently skipped.
    if (stream is! String ||
        stream.trim().isEmpty ||
        raw is! List ||
        hasMore is! bool ||
        (nextCursor != null &&
            (nextCursor is! String ||
                nextCursor.trim().isEmpty ||
                nextCursor.length > 1000)) ||
        (hasMore == true &&
            (nextCursor is! String || nextCursor.trim().isEmpty)) ||
        raw.any((item) => item is! Map<String, dynamic>)) {
      throw const FormatException('Invalid synchronization pull page.');
    }

    return SyncPullPage(
      stream: stream,
      data: raw.cast<Map<String, dynamic>>(),
      nextCursor: nextCursor as String?,
      hasMore: hasMore,
    );
  }

  final String stream;
  final List<Map<String, dynamic>> data;
  final String? nextCursor;
  final bool hasMore;
}

class SyncStatusSnapshot {
  const SyncStatusSnapshot({
    required this.pending,
    required this.rejected,
    this.lastSyncedAt,
  });

  final int pending;
  final int rejected;
  final DateTime? lastSyncedAt;
}

class SyncRunResult {
  const SyncRunResult({
    required this.pushed,
    required this.rejected,
    required this.pulled,
    required this.status,
  });

  final int pushed;
  final int rejected;
  final int pulled;
  final SyncStatusSnapshot status;
}

class MobileSyncException implements Exception {
  const MobileSyncException(this.message, {this.statusCode});

  final String message;
  final int? statusCode;

  @override
  String toString() => message;
}
