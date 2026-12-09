import 'dart:convert';

import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/purchasing/data/goods_receipt_draft.dart';
import 'package:businessos_pharmacy/features/purchasing/data/goods_receipt_draft_store.dart';
import 'package:businessos_pharmacy/features/purchasing/data/offline_goods_receipt_queue.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('accepted receipt blocks a second stale submission until order reflects receipt', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    Future<void> snapshot(String received) async {
      final lines = jsonEncode([
        {
          'id': 'line',
          'ordered_quantity': '10',
          'received_quantity': received,
          'batch_tracking_required': true,
          'expiry_tracking_required': true,
        },
      ]);
      await db.customStatement(
        """
        INSERT INTO local_purchase_orders (id,supplier_id,number,status,currency,grand_total,lines_json)
        VALUES ('order','supplier','PO1','approved','AFN','100',?)
        ON CONFLICT(id) DO UPDATE SET lines_json=excluded.lines_json
      """,
        [lines],
      );
    }

    await snapshot('0');
    final queue = OfflineGoodsReceiptQueue(db);
    Future<String> enqueue(String previous) => queue.enqueue(
      purchaseOrderId: 'order',
      orderStatus: 'approved',
      receivedAt: DateTime(2026, 12, 4),
      requireCachedOrder: true,
      lines: [
        GoodsReceiptDraftLine(
          purchaseOrderLineId: 'line',
          orderedQuantity: '10',
          previouslyReceivedQuantity: previous,
          receivedQuantity: '2',
          unitCost: '10',
          batchNumber: 'B1',
          expiresAt: '2027-12-04',
          requiresBatch: true,
          requiresExpiry: true,
        ),
      ],
    );
    await expectLater(enqueue('1'), throwsFormatException);
    final store = GoodsReceiptDraftStore(db);
    await store.save('order', {
      'line': {'quantity': '2'},
    });
    final key = await enqueue('0');
    expect(await store.load('order'), isEmpty);
    final sync = MobileSyncRepository(db);
    final events = await sync.pendingOutbox();
    await sync.markSending(events);
    await sync.acknowledge(
      events.single,
      SyncPushResult(
        idempotencyKey: key,
        status: 'accepted',
        serverId: 'receipt-1',
      ),
    );
    expect(await sync.pendingOutbox(), isEmpty);
    await expectLater(enqueue('0'), throwsFormatException);
    await snapshot('2');
    await expectLater(enqueue('0'), throwsFormatException);
    await enqueue('2');
    expect(await sync.pendingOutbox(), hasLength(1));
    expect(
      (await db
              .customSelect('SELECT COUNT(*) AS n FROM local_inventory_batches')
              .getSingle())
          .read<int>('n'),
      0,
    );
  });
}
