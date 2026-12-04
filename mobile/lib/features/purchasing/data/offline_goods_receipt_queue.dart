import 'dart:convert';
import 'dart:math';

import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/purchasing/data/goods_receipt_draft.dart';
import 'package:businessos_pharmacy/features/purchasing/data/goods_receipt_draft_store.dart';
import 'package:drift/drift.dart';

/// Durable offline outbox: the server must validate before any stock changes.
class OfflineGoodsReceiptQueue {
  const OfflineGoodsReceiptQueue(this.database);

  final PharmacyDatabase database;

  Future<String> enqueue({
    required String purchaseOrderId,
    required String orderStatus,
    required List<GoodsReceiptDraftLine> lines,
    required DateTime receivedAt,
    bool requireCachedOrder = false,
  }) async {
    final errors = GoodsReceiptDraftValidator.validate(
      lines,
      orderStatus: orderStatus,
    );
    if (errors.isNotEmpty) {
      throw FormatException(errors.join(' '));
    }
    if (purchaseOrderId.trim().isEmpty) {
      throw const FormatException('Purchase order ID is required.');
    }

    final String normalizedOrderId = purchaseOrderId.trim();
    final random = Random.secure();
    final nonce = List<int>.generate(
      16,
      (_) => random.nextInt(256),
    ).map((byte) => byte.toRadixString(16).padLeft(2, '0')).join();
    final key = 'grn:${DateTime.now().microsecondsSinceEpoch}:$nonce';
    final payload = <String, Object?>{
      'local_id': key,
      'idempotency_key': key,
      'purchase_order_id': normalizedOrderId,
      'received_at': receivedAt.toUtc().toIso8601String(),
      'lines': lines
          .where((line) => FixedDecimal.parse(line.receivedQuantity).isPositive)
          .map((line) => line.toPayload())
          .toList(),
    };
    final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;

    // Do not allow two unresolved receipts for the same purchase order.
    // Their quantities would each be based on the same cached stock state.
    await database.transaction(() async {
      final outstanding = await database.customSelect('''
        SELECT payload_json
        FROM sync_outbox_entries
        WHERE event_type = 'goods_receipt.create'
          AND status IN ('pending', 'retry', 'sending', 'rejected')
        ''').get();
      for (final row in outstanding) {
        final Object? existing;
        try {
          existing = jsonDecode(row.read<String>('payload_json'));
        } on FormatException {
          throw const FormatException(
            'An existing offline receipt is corrupted. Resolve the local synchronization queue before adding another receipt.',
          );
        }
        if (existing is! Map) {
          throw const FormatException(
            'An existing offline receipt has an invalid payload.',
          );
        }
        if (existing['purchase_order_id']?.toString().trim() ==
            normalizedOrderId) {
          throw const FormatException(
            'This purchase order already has an unresolved offline receipt. '
            'Synchronize or resolve that receipt before queuing another.',
          );
        }
      }
      if (requireCachedOrder) {
        await _validateAndGuardCachedOrder(
          normalizedOrderId,
          orderStatus,
          lines,
          now,
        );
      }
      await database.customStatement(
        '''
        INSERT INTO sync_outbox_entries (
          idempotency_key, aggregate_type, aggregate_id, event_type,
          payload_json, status, attempt_count, created_at, updated_at
        ) VALUES (?, ?, ?, ?, ?, 'pending', 0, ?, ?)
        ''',
        <Object?>[
          key,
          'goods_receipt',
          key,
          'goods_receipt.create',
          jsonEncode(payload),
          now,
          now,
        ],
      );
      if (requireCachedOrder) {
        await GoodsReceiptDraftStore(database).delete(normalizedOrderId);
      }
    });
    return key;
  }

  /// Called inside the outbox transaction. A second receipt must not be
  /// prepared against the same order snapshot after a successful push but
  /// before a new pull. The guard records expected received quantities only.
  Future<void> _validateAndGuardCachedOrder(
    String orderId,
    String status,
    List<GoodsReceiptDraftLine> lines,
    int now,
  ) async {
    final order = await database
        .customSelect(
          'SELECT status, lines_json FROM local_purchase_orders WHERE id = ? AND is_deleted = 0',
          variables: [Variable<String>(orderId)],
        )
        .getSingleOrNull();
    if (order == null || order.read<String>('status') != status.trim()) {
      throw const FormatException(
        'Purchase order changed. Refresh and reopen it.',
      );
    }
    final raw = jsonDecode(order.read<String>('lines_json'));
    if (raw is! List || raw.any((line) => line is! Map)) {
      throw const FormatException('Cached purchase order is invalid.');
    }
    final current = <String, Map<dynamic, dynamic>>{
      for (final line in raw.cast<Map<dynamic, dynamic>>())
        line['id'].toString(): line,
    };
    final guardKey = 'goods_receipt.awaiting_pull.v1:$orderId';
    final guard = await database
        .customSelect(
          'SELECT value FROM app_metadata WHERE key = ?',
          variables: [Variable<String>(guardKey)],
        )
        .getSingleOrNull();
    if (guard != null) {
      final previous = jsonDecode(guard.read<String>('value'));
      if (previous is! Map ||
          previous.entries.any((entry) {
            final actual = current[entry.key];
            return actual == null ||
                FixedDecimal.parse(
                      actual['received_quantity']?.toString() ?? '0',
                    ).compareTo(FixedDecimal.parse(entry.value.toString())) <
                    0;
          })) {
        throw const FormatException(
          'The previous receipt is awaiting a refreshed purchase order. Synchronize before receiving again.',
        );
      }
    }
    final expected = <String, String>{};
    for (final line in lines) {
      final id = line.purchaseOrderLineId.trim();
      final row = current[id];
      if (row == null ||
          FixedDecimal.parse(row['ordered_quantity']?.toString() ?? '0') !=
              FixedDecimal.parse(line.orderedQuantity) ||
          FixedDecimal.parse(row['received_quantity']?.toString() ?? '0') !=
              FixedDecimal.parse(line.previouslyReceivedQuantity) ||
          (row['batch_tracking_required'] == true) != line.requiresBatch ||
          (row['expiry_tracking_required'] == true) != line.requiresExpiry) {
        throw const FormatException(
          'Order lines changed. Refresh and reopen the worksheet.',
        );
      }
      final quantity = FixedDecimal.parse(line.receivedQuantity);
      if (quantity.isPositive) {
        expected[id] =
            (FixedDecimal.parse(line.previouslyReceivedQuantity) + quantity)
                .toString();
      }
    }
    await database.customStatement(
      """
      INSERT INTO app_metadata (key, value, updated_at) VALUES (?, ?, ?)
      ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at
      """,
      [guardKey, jsonEncode(expected), now],
    );
  }
}
