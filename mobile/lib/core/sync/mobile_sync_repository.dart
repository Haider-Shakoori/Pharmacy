import 'dart:convert';

import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:drift/drift.dart';

class MobileSyncRepository {
  const MobileSyncRepository(this._database);

  final PharmacyDatabase _database;

  Future<void> upgradeLegacyPaymentRequests() async {
    await _database.transaction(() async {
      final rows = await _database.customSelect("""
        SELECT o.idempotency_key,o.payload_json,r.amount,r.expected_due
        FROM sync_outbox_entries o JOIN local_mobile_payment_requests r ON r.id=o.idempotency_key
        WHERE o.event_type IN ('mobile.customer.payment','mobile.supplier.payment') AND o.status IN ('pending','retry','sending')
        """).get();
      for (final row in rows) {
        final payload = jsonDecode(
          row.read<String>('payload_json'),
        ) as Map<String, dynamic>;
        if (payload.containsKey('expected_balance')) continue;
        payload['expected_balance'] =
            (FixedDecimal.parse(row.read<String>('amount')) +
                    FixedDecimal.parse(row.read<String>('expected_due')))
                .toString();
        await _database.customStatement(
          'UPDATE sync_outbox_entries SET payload_json=? WHERE idempotency_key=?',
          [jsonEncode(payload), row.read<String>('idempotency_key')],
        );
      }
    });
  }

  Future<List<SyncOutboxEvent>> pendingOutbox({
    int limit = 25,
    bool allowMobilePayments = true,
    bool allowCatalogRequests = true,
    bool allowWriteOffs = true,
    bool allowCreditSales = true,
  }) async {
    if (limit < 1 || limit > 25) {
      // Laravel's mobile sync push endpoint accepts at most 25 events.
      throw RangeError.range(limit, 1, 25, 'limit');
    }
    final int now = _seconds(DateTime.now());
    // A process may terminate after marking events as sending. Reclaim only
    // stale leases; idempotency keys remain unchanged across retries.
    return _database.transaction(() async {
      await _database.customStatement(
        '''
        UPDATE sync_outbox_entries
        SET status = 'retry', next_attempt_at = NULL, updated_at = ?
        WHERE status = 'sending' AND updated_at <= ?
        ''',
        <Object?>[now, now - 300],
      );
      final List<QueryRow> rows = await _database
          .customSelect(
            '''
      SELECT idempotency_key, aggregate_id, event_type, payload_json
      FROM sync_outbox_entries
      WHERE status IN ('pending', 'retry')
        AND (next_attempt_at IS NULL OR next_attempt_at <= ?)
        AND (? = 1 OR event_type NOT IN ('mobile.customer.payment','mobile.supplier.payment'))
        AND (? = 1 OR event_type <> 'mobile.medicine.create')
        AND (? = 1 OR event_type <> 'mobile.inventory.write_off')
        AND (? = 1 OR NOT (event_type='sale.completed' AND COALESCE(json_extract(payload_json,'\$.mobile_credit_v1'),0)=1))
      ORDER BY created_at, idempotency_key
      LIMIT ?
      ''',
            variables: <Variable<Object>>[
              Variable<int>(now),
              Variable<int>(allowMobilePayments ? 1 : 0),
              Variable<int>(allowCatalogRequests ? 1 : 0),
              Variable<int>(allowWriteOffs ? 1 : 0),
              Variable<int>(allowCreditSales ? 1 : 0),
              Variable<int>(limit),
            ],
          )
          .get();
      return rows
          .map(
            (QueryRow row) => SyncOutboxEvent.fromRow(
              idempotencyKey: row.read<String>('idempotency_key'),
              aggregateId: row.read<String>('aggregate_id'),
              eventType: row.read<String>('event_type'),
              payloadJson: row.read<String>('payload_json'),
            ),
          )
          .toList(growable: false);
    });
  }

  Future<void> markSending(List<SyncOutboxEvent> events) async {
    if (events.isEmpty) {
      return;
    }

    final int now = _seconds(DateTime.now());

    await _database.transaction(() async {
      for (final SyncOutboxEvent event in events) {
        await _database.customStatement(
          '''
          UPDATE sync_outbox_entries
          SET status = 'sending',
              attempt_count = attempt_count + 1,
              last_error = NULL,
              updated_at = ?
          WHERE idempotency_key = ? AND aggregate_id = ? AND event_type = ? AND status IN ('pending', 'retry')
          ''',
          <Object?>[
            now,
            event.idempotencyKey,
            event.aggregateId,
            event.eventType,
          ],
        );
        final QueryRow changed = await _database
            .customSelect('SELECT changes() AS affected')
            .getSingle();
        if (changed.read<int>('affected') != 1) {
          throw StateError(
            'Outbox event changed before it could be marked sending.',
          );
        }
      }
    });
  }

  Future<void> acknowledge(SyncOutboxEvent event, SyncPushResult result) async {
    if (!result.accepted || result.idempotencyKey != event.idempotencyKey) {
      throw const FormatException('Invalid acknowledgement for outbox event.');
    }
    // A sale cannot be considered synchronized without a durable server
    // reference. Keep its outbox event so the original idempotency key retries.
    if ((event.eventType == 'sale.completed' ||
            event.eventType == 'goods_receipt.create' ||
            event.eventType == 'mobile.medicine.create' ||
            event.eventType == 'mobile.inventory.write_off' ||
            _isMobilePayment(event.eventType)) &&
        (result.serverId == null || result.serverId!.trim().isEmpty)) {
      throw const FormatException(
        'Accepted transaction acknowledgement is missing its server ID.',
      );
    }
    await _database.transaction(() async {
      if (event.eventType == 'sale.completed') {
        await _database.customStatement(
          '''
          UPDATE local_sales
          SET server_id = ?,
              sync_state = 'synced',
              updated_at = ?
          WHERE local_id = ?
          ''',
          <Object?>[
            result.serverId,
            _seconds(DateTime.now()),
            event.aggregateId,
          ],
        );
        // Do not discard the outbox entry if its local sale was missing.
        // Otherwise a successful remote write could become invisible locally.
        final QueryRow updated = await _database
            .customSelect('SELECT changes() AS affected')
            .getSingle();
        if (updated.read<int>('affected') != 1) {
          throw StateError(
            'Sale acknowledgement could not update exactly one local sale.',
          );
        }
      }

      if (_isMobilePayment(event.eventType)) {
        await _database.customStatement(
          "UPDATE local_mobile_payment_requests SET state='accepted', server_id=?,error=NULL WHERE id=? AND state='pending'",
          [result.serverId, event.idempotencyKey],
        );
        final changed = await _database
            .customSelect('SELECT changes() AS affected')
            .getSingle();
        if (changed.read<int>('affected') != 1) {
          throw StateError('Payment request missing on acknowledgement.');
        }
      }
      if (event.eventType == 'mobile.medicine.create') {
        await _database.customStatement(
          "UPDATE local_mobile_catalog_requests SET state='accepted',server_id=?,error=NULL WHERE id=? AND state='pending'",
          [result.serverId, event.idempotencyKey],
        );
        final changed = await _database
            .customSelect('SELECT changes() AS affected')
            .getSingle();
        if (changed.read<int>('affected') != 1) {
          throw StateError('Catalog request missing on acknowledgement.');
        }
      }
      if (event.eventType == 'mobile.inventory.write_off') {
        await _database.customStatement(
          "UPDATE local_mobile_writeoffs SET state='accepted',server_id=?,error=NULL WHERE id=? AND state='pending'",
          [result.serverId, event.idempotencyKey],
        );
        final changed = await _database
            .customSelect('SELECT changes() AS affected')
            .getSingle();
        if (changed.read<int>('affected') != 1) {
          throw StateError('Write-off request missing on acknowledgement.');
        }
      }
      await _database.customStatement(
        "DELETE FROM sync_outbox_entries WHERE idempotency_key = ? AND aggregate_id = ? AND event_type = ? AND status = 'sending'",
        <Object?>[event.idempotencyKey, event.aggregateId, event.eventType],
      );
      final QueryRow removed = await _database
          .customSelect('SELECT changes() AS affected')
          .getSingle();
      if (removed.read<int>('affected') != 1) {
        throw StateError(
          'Sale acknowledgement could not remove exactly one matching outbox event.',
        );
      }
    });
  }

  Future<void> reject(SyncOutboxEvent event, SyncPushResult result) async {
    if (result.accepted || result.idempotencyKey != event.idempotencyKey) {
      throw const FormatException('Invalid rejection for outbox event.');
    }
    final DateTime now = DateTime.now();
    final String nextStatus = result.retryable ? 'retry' : 'rejected';

    await _database.transaction(() async {
      final int attempt = await _attemptCount(event.idempotencyKey);
      final int delaySeconds = _retryDelaySeconds(attempt);
      await _database.customStatement(
        '''
        UPDATE sync_outbox_entries
        SET status = ?,
            last_error = ?,
            next_attempt_at = ?,
            updated_at = ?
        WHERE idempotency_key = ? AND aggregate_id = ? AND event_type = ? AND status = 'sending'
        ''',
        <Object?>[
          nextStatus,
          result.message ?? result.code ?? 'Synchronization rejected.',
          result.retryable
              ? _seconds(now.add(Duration(seconds: delaySeconds)))
              : null,
          _seconds(now),
          event.idempotencyKey,
          event.aggregateId,
          event.eventType,
        ],
      );

      final QueryRow changed = await _database
          .customSelect('SELECT changes() AS affected')
          .getSingle();
      if (changed.read<int>('affected') != 1) {
        throw StateError(
          'Outbox rejection requires one matching sending event.',
        );
      }

      if (event.eventType == 'mobile.inventory.write_off') {
        await _database.customStatement(
          'UPDATE local_mobile_writeoffs SET state=?,error=? WHERE id=?',
          [
            result.retryable ? 'pending' : 'rejected',
            result.message ?? result.code,
            event.idempotencyKey,
          ],
        );
      }
      if (event.eventType == 'mobile.medicine.create') {
        await _database.customStatement(
          "UPDATE local_mobile_catalog_requests SET state=?,error=? WHERE id=?",
          [
            result.retryable ? 'pending' : 'rejected',
            result.message ?? result.code,
            event.idempotencyKey,
          ],
        );
      }
      if (_isMobilePayment(event.eventType)) {
        await _database.customStatement(
          "UPDATE local_mobile_payment_requests SET state=?,error=? WHERE id=?",
          [
            result.retryable ? 'pending' : 'rejected',
            result.message ?? result.code,
            event.idempotencyKey,
          ],
        );
      }

      if (event.eventType == 'sale.completed' &&
          !result.retryable && result.message == prescriptionRejection) {
        // The server has contradicted our cached prescription policy.
        // Force a resumable authoritative medicine replay on the next pull.
        await _database.customStatement(
          "DELETE FROM sync_checkpoints WHERE stream='medicines'",
        );
        await _database.customStatement(
          "INSERT INTO app_metadata(key,value,updated_at) VALUES ('sync.incomplete:medicines','1',?) ON CONFLICT(key) DO UPDATE SET value='1',updated_at=excluded.updated_at",
          [_seconds(now)],
        );
      }

      if (event.eventType == 'sale.completed') {
        await _database.customStatement(
          '''
          UPDATE local_sales
          SET sync_state = ?,
              updated_at = ?
          WHERE local_id = ?
          ''',
          <Object?>[
            result.retryable ? 'pending' : 'rejected',
            _seconds(now),
            event.aggregateId,
          ],
        );
        final QueryRow saleChanged = await _database
            .customSelect('SELECT changes() AS affected')
            .getSingle();
        if (saleChanged.read<int>('affected') != 1) {
          throw StateError(
            'Sale rejection could not update exactly one local sale.',
          );
        }
      }
    });
  }

  Future<void> retryTransportFailure(
    List<SyncOutboxEvent> events,
    String message,
  ) async {
    for (final SyncOutboxEvent event in events) {
      // Acknowledged events may already have been removed before a later
      // database or transport operation failed. Never recreate them.
      final row = await _database
          .customSelect(
            'SELECT status FROM sync_outbox_entries WHERE idempotency_key = ? AND aggregate_id = ? AND event_type = ?',
            variables: <Variable<Object>>[
              Variable<String>(event.idempotencyKey),
              Variable<String>(event.aggregateId),
              Variable<String>(event.eventType),
            ],
          )
          .getSingleOrNull();
      if (row?.read<String>('status') != 'sending') continue;
      await reject(
        event,
        SyncPushResult(
          idempotencyKey: event.idempotencyKey,
          status: 'rejected',
          code: 'transport_error',
          message: message,
          retryable: true,
        ),
      );
    }
  }

  /// One-time, resumable local replay of affected streams. No rows deleted.
  Future<void> prepareMetadataBackfill(String stream) async {
    if (![
      'medicines',
      'customers',
      'sales',
      'customer_settlements',
      'supplier_payments',
      'inventory',
      'purchase_invoices',
    ].contains(stream)) {
      return;
    }
    final key = stream == 'medicines'
        ? 'mobile.v3.prescription_policy:medicines'
        : ['inventory', 'purchase_invoices'].contains(stream)
        ? 'mobile.v2.return_provenance:$stream'
        : 'mobile.v2.metadata_replay:$stream';
    await _database.transaction(() async {
      final marker = await _database
          .customSelect(
            'SELECT value FROM app_metadata WHERE key=?',
            variables: [Variable<String>(key)],
          )
          .getSingleOrNull();
      if (marker != null) return;
      final now = _seconds(DateTime.now());
      await _database.customStatement(
        'DELETE FROM sync_checkpoints WHERE stream=?',
        [stream],
      );
      await _database.customStatement(
        'INSERT INTO app_metadata(key,value,updated_at) VALUES (?,?,?)',
        [key, 'started', now],
      );
      if (stream == 'sales') {
        await _database.customStatement(
          """
          INSERT INTO app_metadata(key,value,updated_at) VALUES (?,?,?)
          ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at
          """,
          ['finance.complete.v1:sales', '0', now],
        );
      }
    });
  }

  Future<bool> hasIncompletePage(String stream) async {
    final row = await _database
        .customSelect(
          'SELECT value FROM app_metadata WHERE key=?',
          variables: [Variable<String>('sync.incomplete:$stream')],
        )
        .getSingleOrNull();
    return row?.read<String>('value') == '1';
  }

  Future<String?> checkpoint(String stream) async {
    final QueryRow? row = await _database
        .customSelect(
          'SELECT cursor FROM sync_checkpoints WHERE stream = ? LIMIT 1',
          variables: <Variable<Object>>[Variable<String>(stream)],
        )
        .getSingleOrNull();

    return row?.readNullable<String>('cursor');
  }

  Future<void> applyPullPage(SyncPullPage page) async {
    const supportedStreams = <String>{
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
    if (!supportedStreams.contains(page.stream)) {
      throw const FormatException('Unsupported local synchronization stream.');
    }
    if (page.nextCursor != null &&
        (page.nextCursor!.trim().isEmpty || page.nextCursor!.length > 1000)) {
      throw const FormatException('Invalid synchronization cursor.');
    }
    if (page.hasMore && page.nextCursor == null) {
      throw const FormatException(
        'Missing synchronization continuation cursor.',
      );
    }
    await _database.transaction(() async {
      for (final Map<String, dynamic> item in page.data) {
        switch (page.stream) {
          case 'medicines':
            await _applyMedicine(item);
            break;
          case 'inventory':
            await _applyInventory(item);
            await _applyReturnProvenance('batch', item);
            break;
          case 'customers':
            await _applyCustomer(item);
            await _applyCustomerFinance(item);
            break;
          case 'suppliers':
            await _applySupplier(item);
            break;
          case 'cashier_shifts':
            await _applyCashierShift(item);
            break;
          case 'daily_closings':
            await _applyReportClosing(item);
            break;
          case 'sales':
          case 'purchase_invoices':
          case 'supplier_payments':
          case 'customer_settlements':
            await _applyFinance(page.stream, item);
            if (page.stream == 'purchase_invoices') {
              await _applyReturnProvenance('invoice', item);
            }
            break;
          case 'stock_movements':
            await _applyStockMovement(item);
            break;
          case 'stock_locations':
            await _applyStockLocation(item);
            break;
          case 'purchase_orders':
            await _applyPurchaseOrder(item);
            break;
          default:
            throw const FormatException(
              'Unsupported local synchronization stream.',
            );
        }
      }

      if (page.stream == 'inventory' || page.stream == 'stock_movements') {
        await _database.customStatement("""
          UPDATE local_mobile_writeoffs SET state='reflected'
          WHERE state='accepted' AND EXISTS(
            SELECT 1 FROM local_stock_movement_history h WHERE h.source_id=local_mobile_writeoffs.server_id
            AND h.batch_id=local_mobile_writeoffs.batch_id AND h.is_deleted=0
          ) AND EXISTS(SELECT 1 FROM local_inventory_batches b WHERE b.id=local_mobile_writeoffs.batch_id AND b.available_quantity IN ('0','0.0000'))
          """);
      }
      if (page.stream == 'medicines') {
        await _database.customStatement("""
          UPDATE local_mobile_catalog_requests SET state='reflected'
          WHERE state='accepted' AND EXISTS(SELECT 1 FROM local_medicines m
            WHERE m.id=local_mobile_catalog_requests.server_id AND m.is_deleted=0)
          """);
      }
      if ([
        'sales',
        'purchase_invoices',
        'customer_settlements',
        'supplier_payments',
      ].contains(page.stream)) {
        await _reconcilePaymentRequests();
      }
      if ([
        'sales',
        'purchase_invoices',
        'supplier_payments',
        'customer_settlements',
        'daily_closings',
        'cashier_shifts',
      ].contains(page.stream)) {
        await _database.customStatement(
          """
          INSERT INTO app_metadata (key, value, updated_at) VALUES (?, ?, ?)
          ON CONFLICT(key) DO UPDATE SET value = excluded.value, updated_at = excluded.updated_at
          """,
          [
            'finance.complete.v1:${page.stream}',
            page.hasMore ? '0' : '1',
            _seconds(DateTime.now()),
          ],
        );
      }

      await _database.customStatement(
        "INSERT INTO app_metadata(key,value,updated_at) VALUES(?,?,?) ON CONFLICT(key) DO UPDATE SET value=excluded.value,updated_at=excluded.updated_at",
        [
          'sync.incomplete:${page.stream}',
          page.hasMore ? '1' : '0',
          _seconds(DateTime.now()),
        ],
      );
      final int now = _seconds(DateTime.now());
      if (!page.hasMore) {
        await _database.customStatement(
          "UPDATE app_metadata SET value='complete',updated_at=? WHERE key=?",
          [
            now,
            page.stream == 'medicines'
                ? 'mobile.v3.prescription_policy:medicines'
                : 'mobile.v2.metadata_replay:${page.stream}',
          ],
        );
      }
      await _database.customStatement(
        '''
        INSERT INTO sync_checkpoints (stream, cursor, last_synced_at)
        VALUES (?, ?, ?)
        ON CONFLICT(stream) DO UPDATE SET
          cursor = excluded.cursor,
          last_synced_at = excluded.last_synced_at
        ''',
        <Object?>[page.stream, page.nextCursor, now],
      );
    });
  }

  /// Only definitively rejected new mobile requests may be archived.
  /// Retain the original payload and error for audit, never re-key or post it.
  Future<List<RejectedMobileRequest>> rejectedRequests(String actorId) async {
    final rows = await _database
        .customSelect(
          """
      SELECT o.idempotency_key,o.event_type,o.last_error
      FROM sync_outbox_entries o
      JOIN (
        SELECT id,actor_id,state FROM local_mobile_payment_requests
        UNION ALL SELECT id,actor_id,state FROM local_mobile_catalog_requests
        UNION ALL SELECT id,actor_id,state FROM local_mobile_writeoffs
      ) r ON r.id=o.idempotency_key
      WHERE o.status='rejected' AND r.state='rejected' AND r.actor_id=?
      ORDER BY o.created_at,o.idempotency_key
      """,
          variables: [Variable<String>(actorId)],
        )
        .get();
    return rows
        .map(
          (r) => RejectedMobileRequest(
            r.read<String>('idempotency_key'),
            r.read<String>('event_type'),
            r.readNullable<String>('last_error'),
          ),
        )
        .toList();
  }

  Future<List<RejectedMobileRequest>> rejectedSales(String actorId) async {
    final rows = await _database.customSelect("""
      SELECT o.idempotency_key,o.event_type,o.last_error,o.payload_json
      FROM sync_outbox_entries o JOIN local_sales s ON s.local_id=o.aggregate_id
      WHERE o.status='rejected' AND o.event_type='sale.completed'
        AND s.sync_state='rejected' AND s.server_id IS NULL
      ORDER BY o.created_at,o.idempotency_key
    """).get();
    final requests = <RejectedMobileRequest>[];
    for (final row in rows) {
      try {
        final payload = jsonDecode(row.read<String>('payload_json'));
        if (payload is Map &&
            payload['cashier_user_id']?.toString() == actorId) {
          requests.add(
            RejectedMobileRequest(
              row.read<String>('idempotency_key'),
              row.read<String>('event_type'),
              row.readNullable<String>('last_error'),
            ),
          );
        }
      } on FormatException {
        // A malformed local payload is not safe to attribute to this user.
      }
    }
    return requests;
  }

  /// Local-only resolution for a confirmed unposted test sale. Never
  /// reverse a posted sale or synthesize stock from rejected quantities.
  Future<void> cancelRejectedPrescriptionTestSale(
    String key,
    String actorId, {
    required bool verifiedUnpostedTestSale,
  }) async {
    if (!verifiedUnpostedTestSale) {
      throw StateError(
        'Verify the exact transaction on the server before cancellation.',
      );
    }
    await _database.transaction(() async {
      final row = await _database
          .customSelect(
            """
        SELECT o.aggregate_id,o.payload_json,o.last_error
        FROM sync_outbox_entries o JOIN local_sales s ON s.local_id=o.aggregate_id
        WHERE o.idempotency_key=? AND o.event_type='sale.completed' AND o.status='rejected'
          AND s.status='completed' AND s.sync_state='rejected' AND s.server_id IS NULL
      """,
            variables: [Variable<String>(key)],
          )
          .getSingleOrNull();
      if (row == null ||
          row.readNullable<String>('last_error') != prescriptionRejection) {
        throw StateError(
          'Only an unposted prescription-rejected test sale may be cancelled here.',
        );
      }
      final saleId = row.read<String>('aggregate_id');
      final payload = jsonDecode(row.read<String>('payload_json'));
      if (payload is! Map ||
          payload['cashier_user_id']?.toString() != actorId ||
          payload['local_id'] != saleId ||
          payload['idempotency_key'] != key) {
        throw StateError('Sale identity or ownership does not match.');
      }
      final posted = await _database
          .customSelect(
            'SELECT id FROM local_report_sale_details WHERE idempotency_key=? LIMIT 1',
            variables: [Variable<String>(key)],
          )
          .getSingleOrNull();
      if (posted != null) {
        throw StateError(
          'A matching server sale exists. Do not cancel this local transaction.',
        );
      }
      final stamp = _seconds(DateTime.now());
      // Quarantine only affected cached batches until authoritative inventory
      // is pulled again. Adding the rejected amount could overstate stock.
      await _database.customStatement(
        """
        UPDATE local_inventory_batches SET available_quantity='0.0000'
        WHERE id IN (SELECT a.product_batch_id FROM local_sale_batch_allocations a
          JOIN local_sale_lines l ON l.local_id=a.sale_line_local_id WHERE l.sale_local_id=?)
      """,
        [saleId],
      );
      await _database.customStatement(
        "UPDATE local_sales SET status='cancelled',sync_state='archived',updated_at=? WHERE local_id=?",
        [stamp, saleId],
      );
      await _database.customStatement(
        "UPDATE sync_outbox_entries SET status='archived',next_attempt_at=NULL,updated_at=? WHERE idempotency_key=?",
        [stamp, key],
      );
      await _database.customStatement(
        "DELETE FROM sync_checkpoints WHERE stream='inventory'",
      );
      await _database.customStatement(
        """
        INSERT INTO app_metadata(key,value,updated_at) VALUES ('sync.incomplete:inventory','1',?)
        ON CONFLICT(key) DO UPDATE SET value='1',updated_at=excluded.updated_at
      """,
        [stamp],
      );
    });
  }

  /// Requeue only a definitively rejected, unposted prescription sale.
  /// Caller must hold exclusive local maintenance and verify server identity.
  Future<void> correctRejectedPrescriptionSale(
    String key,
    String actorId,
    String reference, {
    required Future<void> Function(String key, String location) verifyUnposted,
  }) async {
    final prescription = reference.trim();
    if (prescription.isEmpty || prescription.length > 120) {
      throw StateError('Verify the unposted sale and enter a valid prescription reference.');
    }
    await _database.transaction(() async {
      final row = await _database.customSelect(
        """
        SELECT o.aggregate_id,o.payload_json,o.last_error,s.stock_location_id
        FROM sync_outbox_entries o JOIN local_sales s ON s.local_id=o.aggregate_id
        WHERE o.idempotency_key=? AND o.event_type='sale.completed'
          AND o.status='rejected' AND s.status='completed'
          AND s.sync_state='rejected' AND s.server_id IS NULL
        """,
        variables: [Variable<String>(key)],
      ).getSingleOrNull();
      if (row == null || row.readNullable<String>('last_error') != prescriptionRejection) {
        throw StateError('This sale is not eligible for prescription correction.');
      }
      final id = row.read<String>('aggregate_id');
      final payload = jsonDecode(row.read<String>('payload_json'));
      if (payload is! Map<String, dynamic> ||
          payload['cashier_user_id']?.toString() != actorId ||
          payload['local_id'] != id || payload['idempotency_key'] != key) {
        throw StateError('Sale identity or ownership does not match.');
      }
      final posted = await _database.customSelect(
        'SELECT 1 AS found FROM local_report_sale_details WHERE idempotency_key=? LIMIT 1',
        variables: [Variable<String>(key)],
      ).getSingleOrNull();
      if (posted != null) {
        throw StateError('A matching server sale exists.');
      }
      await verifyUnposted(key, row.read<String>('stock_location_id'));
      final stamp = _seconds(DateTime.now());
      payload['prescription_reference'] = prescription;
      await _database.customStatement(
        "UPDATE local_sales SET prescription_reference=?,sync_state='pending',updated_at=? WHERE local_id=?",
        [prescription, stamp, id],
      );
      await _database.customStatement(
        "UPDATE sync_outbox_entries SET payload_json=?,status='pending',last_error=NULL,next_attempt_at=NULL,updated_at=? WHERE idempotency_key=?",
        [jsonEncode(payload), stamp, key],
      );
    });
  }

  static const prescriptionRejection =
      'A prescription reference is required for prescription-only medicines.';

  Future<void> archiveRejectedRequest(String key, String actorId) async {
    await _database.transaction(() async {
      final row = await _database
          .customSelect(
            "SELECT event_type FROM sync_outbox_entries WHERE idempotency_key=? AND status='rejected'",
            variables: [Variable<String>(key)],
          )
          .getSingleOrNull();
      final table = switch (row?.read<String>('event_type')) {
        'mobile.customer.payment' ||
        'mobile.supplier.payment' => 'local_mobile_payment_requests',
        'mobile.medicine.create' => 'local_mobile_catalog_requests',
        'mobile.inventory.write_off' => 'local_mobile_writeoffs',
        _ => throw StateError('Only rejected mobile requests may be archived.'),
      };
      await _database.customStatement(
        "UPDATE $table SET state='archived' WHERE id=? AND actor_id=? AND state='rejected'",
        [key, actorId],
      );
      final changed = await _database
          .customSelect('SELECT changes() AS affected')
          .getSingle();
      if (changed.read<int>('affected') != 1) {
        throw StateError('Request ownership or state changed.');
      }
      await _database.customStatement(
        "UPDATE sync_outbox_entries SET status='archived',updated_at=? WHERE idempotency_key=? AND status='rejected'",
        [_seconds(DateTime.now()), key],
      );
    });
  }

  Future<SyncStatusSnapshot> status() async {
    final QueryRow counts = await _database.customSelect('''
      SELECT
        SUM(CASE WHEN status IN ('pending', 'retry', 'sending') THEN 1 ELSE 0 END) AS pending,
        SUM(CASE WHEN status = 'rejected' THEN 1 ELSE 0 END) AS rejected
      FROM sync_outbox_entries
      ''').getSingle();

    final QueryRow last = await _database
        .customSelect(
          'SELECT MAX(last_synced_at) AS last_synced_at FROM sync_checkpoints',
        )
        .getSingle();

    final int? lastSeconds = last.readNullable<int>('last_synced_at');

    return SyncStatusSnapshot(
      pending: counts.readNullable<int>('pending') ?? 0,
      rejected: counts.readNullable<int>('rejected') ?? 0,
      lastSyncedAt: lastSeconds == null
          ? null
          : DateTime.fromMillisecondsSinceEpoch(
              lastSeconds * 1000,
              isUtc: true,
            ).toLocal(),
    );
  }

  Future<int> _attemptCount(String idempotencyKey) async {
    final QueryRow? row = await _database
        .customSelect(
          '''
          SELECT attempt_count
          FROM sync_outbox_entries
          WHERE idempotency_key = ?
          LIMIT 1
          ''',
          variables: <Variable<Object>>[Variable<String>(idempotencyKey)],
        )
        .getSingleOrNull();

    return row?.read<int>('attempt_count') ?? 0;
  }

  int _retryDelaySeconds(int attempt) {
    final int exponent = attempt < 0 ? 0 : (attempt > 6 ? 6 : attempt);
    return 30 * (1 << exponent);
  }

  bool _snapshotBool(Map<String, dynamic> item, String field) {
    final Object? value = item[field];
    if (value == null) return false;
    if (value is! bool) {
      throw FormatException('Synchronization snapshot has invalid $field.');
    }
    return value;
  }

  String _requiredSnapshotId(Map<String, dynamic> item, String field) {
    final Object? value = item[field];
    if (value is! String || value.trim().isEmpty) {
      throw FormatException('Synchronization snapshot has invalid $field.');
    }
    return value.trim();
  }

  // Laravel user primary keys are integers on older servers; mobile user
  // identities are stored as strings. Do not coerce null, bool, fractional
  // numbers, or other invalid identifiers into a different user's ID.
  String _snapshotUserId(Map<String, dynamic> item) {
    final value = item['user_id'];
    if (value is int && value > 0) {
      return value.toString();
    }
    return _requiredSnapshotId(item, 'user_id');
  }

  Future<void> _applyStockLocation(Map<String, dynamic> item) {
    return _database.customStatement(
      """
      INSERT INTO local_stock_locations
        (id, branch_id, code, name, kind, is_active, is_deleted, server_updated_at)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?)
      ON CONFLICT(id) DO UPDATE SET
        branch_id = excluded.branch_id, code = excluded.code,
        name = excluded.name, kind = excluded.kind, is_active = excluded.is_active,
        is_deleted = excluded.is_deleted, server_updated_at = excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_stock_locations.server_updated_at
      """,
      [
        _requiredSnapshotId(item, 'id'),
        _requiredSnapshotId(item, 'branch_id'),
        _requiredSnapshotId(item, 'code'),
        _requiredSnapshotId(item, 'name'),
        item['kind']?.toString(),
        _snapshotBool(item, 'is_active') ? 1 : 0,
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
      ],
    );
  }

  Future<void> _applySupplier(Map<String, dynamic> item) {
    return _database.customStatement(
      '''
      INSERT INTO local_suppliers
        (id, code, name, phone, contact_person, is_active, is_deleted, server_updated_at)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?)
      ON CONFLICT(id) DO UPDATE SET
        code = excluded.code, name = excluded.name,
        phone = excluded.phone, contact_person = excluded.contact_person,
        is_active = excluded.is_active, is_deleted = excluded.is_deleted,
        server_updated_at = excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_suppliers.server_updated_at
      ''',
      <Object?>[
        _requiredSnapshotId(item, 'id'),
        item['code']?.toString(),
        _requiredSnapshotId(item, 'name'),
        item['phone']?.toString(),
        item['contact_person']?.toString(),
        _snapshotBool(item, 'is_active') ? 1 : 0,
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
      ],
    );
  }

  Future<void> _applyPurchaseOrder(Map<String, dynamic> item) {
    final Object? rawLines = item['lines'];
    if (rawLines != null &&
        (rawLines is! List || rawLines.any((line) => line is! Map))) {
      throw const FormatException(
        'Purchase order lines must be a list of records.',
      );
    }
    final String grandTotal = item['grand_total']?.toString() ?? '0';
    if (FixedDecimal.parse(grandTotal).isNegative) {
      throw const FormatException('Purchase order total cannot be negative.');
    }
    return _database.customStatement(
      '''
      INSERT INTO local_purchase_orders
        (id, supplier_id, number, status, order_date, expected_date,
         currency, grand_total, lines_json, is_deleted, server_updated_at)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
      ON CONFLICT(id) DO UPDATE SET
        supplier_id = excluded.supplier_id, number = excluded.number,
        status = excluded.status, order_date = excluded.order_date,
        expected_date = excluded.expected_date, currency = excluded.currency,
        grand_total = excluded.grand_total, lines_json = excluded.lines_json,
        is_deleted = excluded.is_deleted,
        server_updated_at = excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_purchase_orders.server_updated_at
      ''',
      <Object?>[
        _requiredSnapshotId(item, 'id'),
        _requiredSnapshotId(item, 'supplier_id'),
        _requiredSnapshotId(item, 'number'),
        _requiredSnapshotId(item, 'status'),
        item['order_date']?.toString(),
        item['expected_date']?.toString(),
        item['currency'] == null
            ? 'AFN'
            : _requiredSnapshotId(item, 'currency'),
        grandTotal,
        jsonEncode(item['lines'] ?? <Object>[]),
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
      ],
    );
  }

  Future<void> _applyMedicine(Map<String, dynamic> item) {
    return _database.customStatement(
      '''
      INSERT INTO local_medicines (
        id, medicine_code, barcode, strength, dosage_form, medicine_category_id, brand_name, generic_name, sale_unit,
        is_active, is_deleted, server_updated_at, prescription_required
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
      ON CONFLICT(id) DO UPDATE SET
        medicine_code = excluded.medicine_code,
        barcode = CASE WHEN ? = 1 THEN excluded.barcode ELSE local_medicines.barcode END,
        strength = CASE WHEN ? = 1 THEN excluded.strength ELSE local_medicines.strength END,
        dosage_form = CASE WHEN ? = 1 THEN excluded.dosage_form ELSE local_medicines.dosage_form END,
        medicine_category_id = CASE WHEN ? = 1 THEN excluded.medicine_category_id ELSE local_medicines.medicine_category_id END,
        prescription_required = COALESCE(excluded.prescription_required, local_medicines.prescription_required),
        brand_name = excluded.brand_name,
        generic_name = excluded.generic_name,
        sale_unit = excluded.sale_unit,
        is_active = excluded.is_active,
        is_deleted = excluded.is_deleted,
        server_updated_at = excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_medicines.server_updated_at
      ''',
      <Object?>[
        _requiredSnapshotId(item, 'id'),
        item['medicine_code']?.toString(),
        item['barcode']?.toString(),
        item['strength']?.toString(),
        item['dosage_form']?.toString(),
        item['medicine_category_id']?.toString(),
        _requiredSnapshotId(item, 'brand_name'),
        item['generic_name']?.toString(),
        item['sale_unit'] == null
            ? 'unit'
            : _requiredSnapshotId(item, 'sale_unit'),
        _snapshotBool(item, 'is_active') ? 1 : 0,
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
        item['prescription_required'] == null
            ? null
            : (_snapshotBool(item, 'prescription_required') ? 1 : 0),
        item.containsKey('barcode') ? 1 : 0,
        item.containsKey('strength') ? 1 : 0,
        item.containsKey('dosage_form') ? 1 : 0,
        item.containsKey('medicine_category_id') ? 1 : 0,
      ],
    );
  }

  Future<void> _applyInventory(Map<String, dynamic> item) async {
    final Object? rawId = item['id'];
    final Object? rawMedicineId = item['medicine_id'];
    final Object? rawLocationId = item['stock_location_id'];
    if (rawId is! String ||
        rawId.trim().isEmpty ||
        rawMedicineId is! String ||
        rawMedicineId.trim().isEmpty ||
        rawLocationId is! String ||
        rawLocationId.trim().isEmpty) {
      throw const FormatException(
        'Inventory snapshot is missing required identifiers.',
      );
    }
    final String batchId = rawId.trim();
    final String batchStatus = item['status'] == null
        ? 'active'
        : _requiredSnapshotId(item, 'status');
    final String? expiresAt = _optionalSnapshotTimestamp(item, 'expires_at');
    final String? serverCreatedAt = _optionalSnapshotTimestamp(
      item,
      'server_created_at',
    );
    final Object? rawAvailable = item['available_quantity'];
    if (rawAvailable == null || rawAvailable.toString().trim().isEmpty) {
      throw const FormatException(
        'Inventory snapshot is missing available stock.',
      );
    }
    final FixedDecimal serverAvailable = FixedDecimal.parse(
      rawAvailable.toString(),
    );
    if (serverAvailable.isNegative) {
      throw const FormatException(
        'Inventory snapshot cannot contain negative available stock.',
      );
    }
    final String salePrice = item['sale_price']?.toString() ?? '0';
    final String purchaseCost = item['purchase_cost']?.toString() ?? '0';
    if (FixedDecimal.parse(salePrice).isNegative ||
        FixedDecimal.parse(purchaseCost).isNegative) {
      throw const FormatException('Inventory prices cannot be negative.');
    }
    final FixedDecimal outstanding = await _outstandingAllocationQuantity(
      batchId,
    );
    final FixedDecimal effective = serverAvailable - outstanding;
    final FixedDecimal available = effective.isNegative
        ? FixedDecimal.zero
        : effective;

    await _database.customStatement(
      '''
      INSERT INTO local_inventory_batches (
        id, medicine_id, stock_location_id, batch_number, expires_at,
        available_quantity, sale_price, purchase_cost, status,
        is_deleted, server_created_at, server_updated_at
      ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
      ON CONFLICT(id) DO UPDATE SET
        medicine_id = excluded.medicine_id,
        stock_location_id = excluded.stock_location_id,
        batch_number = excluded.batch_number,
        expires_at = excluded.expires_at,
        available_quantity = excluded.available_quantity,
        sale_price = excluded.sale_price,
        purchase_cost = excluded.purchase_cost,
        status = excluded.status,
        is_deleted = excluded.is_deleted,
        server_created_at = excluded.server_created_at,
        server_updated_at = excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_inventory_batches.server_updated_at
      ''',
      <Object?>[
        batchId,
        rawMedicineId.trim(),
        rawLocationId.trim(),
        item['batch_number']?.toString() ?? '',
        expiresAt == null ? null : _seconds(DateTime.parse(expiresAt).toUtc()),
        available.toString(),
        salePrice,
        purchaseCost,
        batchStatus,
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        serverCreatedAt == null
            ? null
            : _seconds(DateTime.parse(serverCreatedAt).toUtc()),
        _serverSeconds(item),
      ],
    );
  }

  Future<void> _applyReturnProvenance(
    String kind,
    Map<String, dynamic> item,
  ) async {
    await _database.customStatement(
      """
      INSERT INTO local_return_provenance(kind,id,supplier_id,receipt_id,server_updated_at) VALUES(?,?,?,?,?)
      ON CONFLICT(kind,id) DO UPDATE SET supplier_id=excluded.supplier_id,receipt_id=excluded.receipt_id,server_updated_at=excluded.server_updated_at
      WHERE excluded.server_updated_at>=local_return_provenance.server_updated_at
      """,
      [
        kind,
        _requiredSnapshotId(item, 'id'),
        item['supplier_id']?.toString(),
        item['goods_receipt_id']?.toString(),
        _serverSeconds(item),
      ],
    );
  }

  Future<FixedDecimal> _outstandingAllocationQuantity(String batchId) async {
    final List<QueryRow> rows = await _database
        .customSelect(
          '''
      SELECT allocation.quantity
      FROM local_sale_batch_allocations allocation
      INNER JOIN local_sale_lines line
        ON line.local_id = allocation.sale_line_local_id
      INNER JOIN local_sales sale
        ON sale.local_id = line.sale_local_id
      WHERE allocation.product_batch_id = ?
        AND sale.sync_state <> 'synced' AND sale.status = 'completed'
      ''',
          variables: <Variable<Object>>[Variable<String>(batchId)],
        )
        .get();

    FixedDecimal total = FixedDecimal.zero;
    for (final QueryRow row in rows) {
      total += FixedDecimal.parse(row.read<String>('quantity'));
    }

    return total;
  }

  String _financeAmount(Map<String, dynamic> item, String field) {
    if (item[field] == null) {
      throw FormatException('Missing financial value: $field');
    }
    final amount = FixedDecimal.parse(item[field].toString());
    if (amount.isNegative) {
      throw FormatException('Negative financial value: $field');
    }
    return amount.toString();
  }

  String _financeCurrency(Map<String, dynamic> item) {
    final currency = _requiredSnapshotId(item, 'currency');
    if (!RegExp(r'^[A-Z]{3}$').hasMatch(currency)) {
      throw const FormatException('Invalid currency');
    }
    return currency;
  }

  Future<void> _applyCustomerFinance(Map<String, dynamic> item) async {
    final credit = item['credit_limit'] == null
        ? null
        : _financeAmount(item, 'credit_limit');
    await _database.customStatement(
      """
      INSERT INTO local_customer_finance (id, credit_limit, email, created_at, server_updated_at)
      VALUES (?, ?, ?, ?, ?)
      ON CONFLICT(id) DO UPDATE SET
        credit_limit = CASE WHEN ? = 1 THEN excluded.credit_limit ELSE local_customer_finance.credit_limit END,
        email = CASE WHEN ? = 1 THEN excluded.email ELSE local_customer_finance.email END,
        created_at = COALESCE(excluded.created_at, local_customer_finance.created_at),
        server_updated_at = excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_customer_finance.server_updated_at
      """,
      [
        _requiredSnapshotId(item, 'id'),
        credit,
        item['email']?.toString(),
        _optionalSnapshotTimestamp(item, 'server_created_at'),
        _serverSeconds(item),
        item.containsKey('credit_limit') ? 1 : 0,
        item.containsKey('email') ? 1 : 0,
      ],
    );
  }

  Future<void> _applyFinance(String stream, Map<String, dynamic> item) async {
    final id = _requiredSnapshotId(item, 'id');
    final stamp = _serverSeconds(item);
    final deleted = _snapshotBool(item, 'is_deleted') ? 1 : 0;
    final currency = _financeCurrency(item);
    if (stream == 'sales') {
      final lines = item['lines'];
      final payments = item['payments'];
      if (lines is! List ||
          payments is! List ||
          lines.any((x) => x is! Map) ||
          payments.any((x) => x is! Map)) {
        throw const FormatException('Invalid sale history.');
      }
      // Persist only fields needed by history; no prescription or cost details.
      final safePayments = <Map<String, String>>[];
      for (final payment in payments.cast<Map<String, dynamic>>()) {
        safePayments.add({
          'method': _requiredSnapshotId(payment, 'method'),
          'amount': _financeAmount(payment, 'amount'),
          'paid_at': _optionalSnapshotTimestamp(payment, 'paid_at') ?? '',
        });
      }
      await _database.customStatement(
        """
        INSERT INTO local_finance_sales (id, customer_id, number, business_date, status, currency, total, paid, due, line_count, payments_json, is_deleted, server_updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(id) DO UPDATE SET customer_id=excluded.customer_id, number=excluded.number,
          business_date=excluded.business_date,status=excluded.status,currency=excluded.currency,
          total=excluded.total,paid=excluded.paid,due=excluded.due,line_count=excluded.line_count,
          payments_json=excluded.payments_json,is_deleted=excluded.is_deleted,server_updated_at=excluded.server_updated_at
        WHERE excluded.server_updated_at >= local_finance_sales.server_updated_at
        """,
        [
          id,
          item['customer_id']?.toString(),
          _requiredSnapshotId(item, 'sale_number'),
          item['business_date']?.toString() ?? '',
          _requiredSnapshotId(item, 'status'),
          currency,
          _financeAmount(item, 'grand_total'),
          _financeAmount(item, 'paid_total'),
          _financeAmount(item, 'due_total'),
          lines.length,
          jsonEncode(safePayments),
          deleted,
          stamp,
        ],
      );
      final reportLines = <Map<String, String?>>[];
      for (final line in lines.cast<Map<String, dynamic>>()) {
        reportLines.add({
          'medicine_id': line['medicine_id']?.toString(),
          'quantity': line['quantity'] == null
              ? null
              : _financeAmount(line, 'quantity'),
          'cost': line['cost_total'] == null
              ? null
              : _financeAmount(line, 'cost_total'),
        });
      }
      await _database.customStatement(
        """
        INSERT INTO local_report_sale_details (id,location_id,cashier_id,idempotency_key,tax,change_amount,lines_json,server_updated_at)
        VALUES (?,?,?,?,?,?,?,?)
        ON CONFLICT(id) DO UPDATE SET location_id=excluded.location_id,cashier_id=excluded.cashier_id,
          idempotency_key=excluded.idempotency_key,tax=excluded.tax,change_amount=excluded.change_amount,lines_json=excluded.lines_json,server_updated_at=excluded.server_updated_at
        WHERE excluded.server_updated_at >= local_report_sale_details.server_updated_at
        AND excluded.server_updated_at = (SELECT server_updated_at FROM local_finance_sales WHERE id=excluded.id)
        """,
        [
          id,
          item['stock_location_id']?.toString(),
          item['created_by']?.toString(),
          item['idempotency_key']?.toString(),
          item['tax_total'] == null ? null : _financeAmount(item, 'tax_total'),
          item['change_total'] == null
              ? null
              : _financeAmount(item, 'change_total'),
          jsonEncode(reportLines),
          stamp,
        ],
      );
    } else if (stream == 'purchase_invoices') {
      await _database.customStatement(
        """
        INSERT INTO local_finance_invoices (id,supplier_id,number,invoice_date,due_date,status,currency,total,paid,due,is_deleted,server_updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(id) DO UPDATE SET supplier_id=excluded.supplier_id,number=excluded.number,
          invoice_date=excluded.invoice_date,due_date=excluded.due_date,status=excluded.status,currency=excluded.currency,
          total=excluded.total,paid=excluded.paid,due=excluded.due,is_deleted=excluded.is_deleted,server_updated_at=excluded.server_updated_at
        WHERE excluded.server_updated_at >= local_finance_invoices.server_updated_at
        """,
        [
          id,
          _requiredSnapshotId(item, 'supplier_id'),
          _requiredSnapshotId(item, 'invoice_number'),
          item['invoice_date']?.toString(),
          item['due_date']?.toString(),
          _requiredSnapshotId(item, 'status'),
          currency,
          _financeAmount(item, 'grand_total'),
          _financeAmount(item, 'paid_total'),
          _financeAmount(item, 'balance_due'),
          deleted,
          stamp,
        ],
      );
    } else if (stream == 'customer_settlements') {
      await _database.customStatement(
        """
        INSERT INTO local_finance_customer_payments (id,customer_id,invoice_id,amount,currency,method,paid_at,is_deleted,server_updated_at)
        VALUES (?,?,?,?,?,?,?,?,?)
        ON CONFLICT(id) DO UPDATE SET customer_id=excluded.customer_id,invoice_id=excluded.invoice_id,
          amount=excluded.amount,currency=excluded.currency,method=excluded.method,paid_at=excluded.paid_at,
          is_deleted=excluded.is_deleted,server_updated_at=excluded.server_updated_at
        WHERE excluded.server_updated_at >= local_finance_customer_payments.server_updated_at
        """,
        [
          id,
          _requiredSnapshotId(item, 'customer_id'),
          _requiredSnapshotId(item, 'sale_id'),
          _financeAmount(item, 'amount'),
          currency,
          _requiredSnapshotId(item, 'method'),
          _optionalSnapshotTimestamp(item, 'paid_at') ?? '',
          (_snapshotBool(item, 'is_reversed') ? 1 : deleted),
          stamp,
        ],
      );
    } else {
      await _database.customStatement(
        """
        INSERT INTO local_finance_supplier_payments (id,supplier_id,invoice_id,number,amount,currency,method,paid_at,is_deleted,server_updated_at)
        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
        ON CONFLICT(id) DO UPDATE SET supplier_id=excluded.supplier_id,invoice_id=excluded.invoice_id,
          number=excluded.number,amount=excluded.amount,currency=excluded.currency,method=excluded.method,
          paid_at=excluded.paid_at,is_deleted=excluded.is_deleted,server_updated_at=excluded.server_updated_at
        WHERE excluded.server_updated_at >= local_finance_supplier_payments.server_updated_at
        """,
        [
          id,
          _requiredSnapshotId(item, 'supplier_id'),
          _requiredSnapshotId(item, 'purchase_invoice_id'),
          _requiredSnapshotId(item, 'payment_number'),
          _financeAmount(item, 'amount'),
          currency,
          _requiredSnapshotId(item, 'method'),
          _optionalSnapshotTimestamp(item, 'paid_at') ?? '',
          (_snapshotBool(item, 'is_reversed') ? 1 : deleted),
          stamp,
        ],
      );
    }
  }

  Future<void> _reconcilePaymentRequests() async {
    final pending = await _database
        .customSelect(
          "SELECT id,kind,invoice_id,server_id,expected_due FROM local_mobile_payment_requests WHERE state='accepted' AND server_id IS NOT NULL",
        )
        .get();
    for (final request in pending) {
      final supplier = request.read<String>('kind') == 'supplier';
      final invoiceTable = supplier
          ? 'local_finance_invoices'
          : 'local_finance_sales';
      final paymentTable = supplier
          ? 'local_finance_supplier_payments'
          : 'local_finance_customer_payments';
      final row = await _database
          .customSelect(
            "SELECT i.due,p.is_deleted AS payment_reversed FROM $invoiceTable i JOIN $paymentTable p ON p.invoice_id=i.id WHERE i.id=? AND p.id=? AND i.is_deleted=0",
            variables: [
              Variable<String>(request.read<String>('invoice_id')),
              Variable<String>(request.read<String>('server_id')),
            ],
          )
          .getSingleOrNull();
      if (row != null &&
          (row.read<int>('payment_reversed') == 1 ||
              FixedDecimal.parse(row.read<String>('due')).compareTo(
                    FixedDecimal.parse(request.read<String>('expected_due')),
                  ) <=
                  0)) {
        await _database.customStatement(
          "UPDATE local_mobile_payment_requests SET state='reflected' WHERE id=? AND state='accepted'",
          [request.read<String>('id')],
        );
      }
    }
  }

  Future<void> _applyStockMovement(Map<String, dynamic> item) async {
    final delta = FixedDecimal.parse(
      _requiredSnapshotId(item, 'quantity_delta'),
    );
    final balance = FixedDecimal.parse(
      _requiredSnapshotId(item, 'balance_after'),
    );
    if (balance.isNegative) {
      throw const FormatException('Stock movement balance is negative.');
    }
    await _database.customStatement(
      """
      INSERT INTO local_stock_movement_history(id,batch_id,medicine_id,location_id,type,delta,balance,source_id,occurred_at,is_deleted,server_updated_at)
      VALUES (?,?,?,?,?,?,?,?,?,?,?)
      ON CONFLICT(id) DO UPDATE SET batch_id=excluded.batch_id,medicine_id=excluded.medicine_id,location_id=excluded.location_id,
      type=excluded.type,delta=excluded.delta,balance=excluded.balance,source_id=excluded.source_id,occurred_at=excluded.occurred_at,
      is_deleted=excluded.is_deleted,server_updated_at=excluded.server_updated_at
      WHERE excluded.server_updated_at>=local_stock_movement_history.server_updated_at
      """,
      [
        _requiredSnapshotId(item, 'id'),
        _requiredSnapshotId(item, 'batch_id'),
        _requiredSnapshotId(item, 'medicine_id'),
        _requiredSnapshotId(item, 'stock_location_id'),
        _requiredSnapshotId(item, 'movement_type'),
        delta.toString(),
        balance.toString(),
        _requiredSnapshotId(item, 'source_id'),
        _optionalSnapshotTimestamp(item, 'occurred_at') ?? '',
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
      ],
    );
  }

  Future<void> _applyCashierShift(Map<String, dynamic> item) async {
    await _database.customStatement(
      """
      INSERT INTO local_cashier_shift_cache(id,user_id,location_id,business_date,status,opened_at,closed_at,is_deleted,server_updated_at)
      VALUES (?,?,?,?,?,?,?,?,?)
      ON CONFLICT(id) DO UPDATE SET user_id=excluded.user_id,location_id=excluded.location_id,
      business_date=excluded.business_date,status=excluded.status,opened_at=excluded.opened_at,
      closed_at=excluded.closed_at,is_deleted=excluded.is_deleted,server_updated_at=excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_cashier_shift_cache.server_updated_at
      """,
      [
        _requiredSnapshotId(item, 'id'),
        _snapshotUserId(item),
        _requiredSnapshotId(item, 'stock_location_id'),
        _requiredSnapshotId(item, 'business_date'),
        _requiredSnapshotId(item, 'status'),
        _optionalSnapshotTimestamp(item, 'opened_at'),
        _optionalSnapshotTimestamp(item, 'closed_at'),
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
      ],
    );
  }

  Future<void> _applyReportClosing(Map<String, dynamic> item) async {
    String? signed(String field) => item[field] == null
        ? null
        : FixedDecimal.parse(item[field].toString()).toString();
    await _database.customStatement(
      """
      INSERT INTO local_report_closings(id,location_id,business_date,status,expected,counted,variance,is_deleted,server_updated_at)
      VALUES (?,?,?,?,?,?,?,?,?)
      ON CONFLICT(id) DO UPDATE SET location_id=excluded.location_id,business_date=excluded.business_date,status=excluded.status,
      expected=excluded.expected,counted=excluded.counted,variance=excluded.variance,is_deleted=excluded.is_deleted,server_updated_at=excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_report_closings.server_updated_at
      """,
      [
        _requiredSnapshotId(item, 'id'),
        _requiredSnapshotId(item, 'stock_location_id'),
        _requiredSnapshotId(item, 'business_date'),
        _requiredSnapshotId(item, 'status'),
        signed('expected_cash') ??
            (throw const FormatException('Missing expected cash')),
        signed('counted_cash'),
        signed('variance'),
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
      ],
    );
  }

  Future<void> _applyCustomer(Map<String, dynamic> item) {
    final String balance = item['balance']?.toString() ?? '0.0000';
    FixedDecimal.parse(balance);
    return _database.customStatement(
      '''
      INSERT INTO local_customers (
        id, name, phone, balance, is_deleted, server_updated_at
      ) VALUES (?, ?, ?, ?, ?, ?)
      ON CONFLICT(id) DO UPDATE SET
        name = excluded.name,
        phone = excluded.phone,
        balance = CASE WHEN ? = 1 THEN excluded.balance ELSE local_customers.balance END,
        is_deleted = excluded.is_deleted,
        server_updated_at = excluded.server_updated_at
      WHERE excluded.server_updated_at >= local_customers.server_updated_at
      ''',
      <Object?>[
        _requiredSnapshotId(item, 'id'),
        _requiredSnapshotId(item, 'name'),
        item['phone']?.toString(),
        balance,
        _snapshotBool(item, 'is_deleted') ? 1 : 0,
        _serverSeconds(item),
        item['balance'] == null ? 0 : 1,
      ],
    );
  }

  String? _optionalSnapshotTimestamp(Map<String, dynamic> item, String field) {
    final Object? raw = item[field];
    if (raw == null) return null;
    if (raw is! String || raw.trim().isEmpty) {
      throw FormatException('Inventory snapshot has an invalid $field.');
    }
    DateTime.parse(raw.trim());
    return raw.trim();
  }

  int _serverSeconds(Map<String, dynamic> item) {
    final Object? raw = item['server_updated_at'];
    if (raw is! String || raw.trim().isEmpty) {
      throw const FormatException(
        'Synchronization snapshot has no server update timestamp.',
      );
    }
    return _seconds(DateTime.parse(raw.trim()).toUtc());
  }

  int _seconds(DateTime value) => value.millisecondsSinceEpoch ~/ 1000;
}

bool _isMobilePayment(String type) =>
    type == 'mobile.customer.payment' || type == 'mobile.supplier.payment';

class RejectedMobileRequest {
  const RejectedMobileRequest(this.key, this.eventType, this.error);
  final String key, eventType;
  final String? error;
}
