import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/catalog/data/mobile_writeoff_queue.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('write-off queues once without changing the cached batch, reconciles exact movement', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final sync = MobileSyncRepository(db);
    final queue = MobileWriteOffQueue(db);
    final user = MobileRegistration(
      tenantId: 'tenant',
      tenantName: 'Test',
      activationId: 'a',
      accessToken: 'token',
      accessExpiresAt: DateTime(2030),
      leaseToken: 'lease',
      leaseExpiresAt: DateTime(2030),
      userId: '1',
      userName: 'Test',
      userEmail: 'test@example.invalid',
      permissions: ['inventory.adjust'],
      supportsInventoryWriteOff: true,
    );
    final batch = <String, dynamic>{
      'id': 'b',
      'medicine_id': 'm',
      'stock_location_id': 'loc',
      'batch_number': 'B1',
      'available_quantity': '20',
      'purchase_cost': '1',
      'sale_price': '2',
      'expires_at': '2020-01-01',
      'status': 'active',
      'server_updated_at': '2026-12-04T00:00:00Z',
    };
    Future<void> pull(String stream, Map<String, dynamic> row) =>
        sync.applyPullPage(
          SyncPullPage(
            stream: stream,
            data: [row],
            nextCursor: 'cursor',
            hasMore: false,
          ),
        );
    await pull('inventory', batch);
    Future<String> enqueue() => queue.enqueue(
      user: user,
      batchId: 'b',
      location: 'loc',
      expectedQuantity: FixedDecimal.parse('20'),
      reason: 'Expired',
      authorize: () async {},
    );
    final key = await enqueue();
    await expectLater(enqueue(), throwsStateError);
    expect(await sync.pendingOutbox(allowWriteOffs: false), isEmpty);
    expect(
      FixedDecimal.parse(
        (await db
                .customSelect(
                  "SELECT available_quantity FROM local_inventory_batches WHERE id='b'",
                )
                .getSingle())
            .read<String>('available_quantity'),
      ).compact,
      '20',
    );
    final events = await sync.pendingOutbox();
    await sync.markSending(events);
    await sync.acknowledge(
      events.single,
      SyncPushResult(
        idempotencyKey: key,
        status: 'accepted',
        serverId: 'adjustment',
      ),
    );
    expect((await queue.requests()).single.state, 'accepted');
    await pull('stock_movements', {
      'id': 'movement',
      'batch_id': 'b',
      'medicine_id': 'm',
      'stock_location_id': 'loc',
      'movement_type': 'adjustment',
      'quantity_delta': '-20',
      'balance_after': '0',
      'source_id': 'adjustment',
      'occurred_at': '2026-12-04T00:00:00Z',
      'server_updated_at': '2026-12-04T00:00:00Z',
    });
    expect((await queue.requests()).single.state, 'accepted');
    await pull('inventory', {
      ...batch,
      'available_quantity': '0',
      'server_updated_at': '2026-12-04T00:01:00Z',
    });
    expect(await queue.requests(), isEmpty);
    expect((await queue.history('loc')).single.delta, '-20.0000');
  });
}
