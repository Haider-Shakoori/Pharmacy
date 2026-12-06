import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:drift/drift.dart';
import 'package:uuid/uuid.dart';

class WriteOffRequestView {
  const WriteOffRequestView(this.batch, this.quantity, this.state, this.error);
  final String batch, quantity, state;
  final String? error;
}

class MobileWriteOffQueue {
  const MobileWriteOffQueue(this.db);
  final PharmacyDatabase db;

  static bool permitted(MobileRegistration user) =>
      user.supportsInventoryWriteOff &&
      user.permissions.contains('inventory.adjust');

  Future<List<WriteOffRequestView>> requests() async {
    final rows = await db.customSelect("""
      SELECT COALESCE(b.batch_number,r.batch_id) AS batch,r.quantity,r.state,r.error
      FROM local_mobile_writeoffs r LEFT JOIN local_inventory_batches b ON b.id=r.batch_id
      WHERE r.state NOT IN ('reflected','archived') ORDER BY r.created_at DESC LIMIT 100
      """).get();
    return rows
        .map(
          (r) => WriteOffRequestView(
            r.read<String>('batch'),
            r.read<String>('quantity'),
            r.read<String>('state'),
            r.readNullable<String>('error'),
          ),
        )
        .toList();
  }

  Future<List<ServerStockMovement>> history(String? location) async {
    final rows = await db
        .customSelect(
          """
      SELECT h.*,COALESCE(m.brand_name,h.medicine_id) AS medicine,
        COALESCE(b.batch_number,h.batch_id) AS batch
      FROM local_stock_movement_history h
      LEFT JOIN local_medicines m ON m.id=h.medicine_id
      LEFT JOIN local_inventory_batches b ON b.id=h.batch_id
      WHERE h.is_deleted=0 AND (? IS NULL OR h.location_id=?)
      ORDER BY h.occurred_at DESC,h.id DESC LIMIT 100
      """,
          variables: [Variable<String>(location), Variable<String>(location)],
        )
        .get();
    return rows
        .map(
          (r) => ServerStockMovement(
            r.read<String>('medicine'),
            r.read<String>('batch'),
            r.read<String>('location_id'),
            r.read<String>('type'),
            r.read<String>('delta'),
            r.read<String>('balance'),
            r.read<String>('occurred_at'),
          ),
        )
        .toList();
  }

  Future<String> enqueue({
    required MobileRegistration user,
    required String batchId,
    required String location,
    required FixedDecimal expectedQuantity,
    required String reason,
    required Future<void> Function() authorize,
  }) async {
    if (!permitted(user)) {
      throw StateError('Write-off capability or permission is unavailable.');
    }
    final explanation = reason.trim();
    if (explanation.isEmpty ||
        explanation.length > 500 ||
        !expectedQuantity.isPositive) {
      throw const FormatException(
        'A positive batch quantity and a reason of up to 500 characters are required.',
      );
    }
    await authorize();
    final key = const Uuid().v4();
    final now = DateTime.now();
    final today =
        DateTime(now.year, now.month, now.day).millisecondsSinceEpoch ~/ 1000;
    return db.transaction(() async {
      final batch = await db
          .customSelect(
            'SELECT available_quantity,expires_at,status FROM local_inventory_batches WHERE id=? AND stock_location_id=? AND is_deleted=0',
            variables: [Variable<String>(batchId), Variable<String>(location)],
          )
          .getSingleOrNull();
      if (batch == null ||
          batch.readNullable<int>('expires_at') == null ||
          batch.read<int>('expires_at') >= today ||
          batch.read<String>('status') == 'recalled' ||
          FixedDecimal.parse(batch.read<String>('available_quantity')) !=
              expectedQuantity) {
        throw StateError(
          'The expired batch changed. Refresh and review it again.',
        );
      }
      final existing = await db
          .customSelect(
            "SELECT id FROM local_mobile_writeoffs WHERE batch_id=? AND state NOT IN ('reflected','archived') LIMIT 1",
            variables: [Variable<String>(batchId)],
          )
          .getSingleOrNull();
      if (existing != null) {
        throw StateError(
          'An earlier write-off must be synchronized or reconciled first.',
        );
      }
      final timestamp = now.millisecondsSinceEpoch ~/ 1000;
      await db.customStatement(
        "INSERT INTO local_mobile_writeoffs(id,batch_id,actor_id,quantity,reason,state,created_at) VALUES(?,?,?,?,?,'pending',?)",
        [
          key,
          batchId,
          user.userId,
          expectedQuantity.toString(),
          explanation,
          timestamp,
        ],
      );
      await db.customStatement(
        "INSERT INTO sync_outbox_entries(idempotency_key,aggregate_type,aggregate_id,event_type,payload_json,status,attempt_count,created_at,updated_at) VALUES(?,'mobile_writeoff',?,'mobile.inventory.write_off',?,'pending',0,?,?)",
        [
          key,
          key,
          jsonEncode({
            'idempotency_key': key,
            'actor_id': user.userId,
            'batch_id': batchId,
            'stock_location_id': location,
            'quantity': expectedQuantity.toString(),
            'reason': explanation,
          }),
          timestamp,
          timestamp,
        ],
      );
      return key;
    });
  }
}

class ServerStockMovement {
  const ServerStockMovement(
    this.medicine,
    this.batch,
    this.location,
    this.type,
    this.delta,
    this.balance,
    this.occurredAt,
  );
  final String medicine, batch, location, type, delta, balance, occurredAt;
}
