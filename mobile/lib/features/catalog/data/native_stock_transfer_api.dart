import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/catalog/data/inventory_workspace_repository.dart';

class NativeStockTransferApi {
  const NativeStockTransferApi(this.transport);
  final MobileSyncTransport transport;
  static bool permitted(MobileRegistration u) =>
      u.supportsStockTransfers &&
      ['inventory.manage', 'inventory.adjust'].every(u.permissions.contains);
  Future<String> post({
    required MobileRegistration user,
    required String key,
    required InventoryBatchView batch,
    required String destination,
    required String quantity,
    required String reason,
  }) async {
    if (!permitted(user) ||
        user.accessExpired ||
        user.serverBusinessDate == null) {
      throw StateError('Synchronize to obtain current transfer authorization.');
    }
    final qty = FixedDecimal.parse(quantity);
    if (!qty.isPositive ||
        qty.compareTo(batch.quantity) > 0 ||
        batch.location == destination ||
        batch.status != 'active' ||
        batch.band == InventoryExpiryBand.expired ||
        reason.trim().isEmpty ||
        reason.trim().length > 200) {
      throw const FormatException(
        'Invalid quantity, batch, destination or reason.',
      );
    }
    final endpoint = ServerEndpoint.fromUri(
      const RegisteredServerPolicy().requireCloud(user),
      ServerEndpointKind.cloud,
    );
    final results = await transport.push(
      endpoint: endpoint,
      registration: user,
      events: [
        SyncOutboxEvent(
          idempotencyKey: key,
          aggregateId: batch.id,
          eventType: 'mobile.stock.transfer',
          payload: {
            'idempotency_key': key,
            'actor_id': user.userId,
            'batch_id': batch.id,
            'source_location_id': batch.location,
            'destination_location_id': destination,
            'quantity': qty.toString(),
            'expected_quantity': batch.quantity.toString(),
            'business_date': user.serverBusinessDate,
            'reason': reason.trim(),
          },
        ),
      ],
    );
    if (results.length != 1 || results.single.idempotencyKey != key) {
      throw StateError('Unknown transfer result. Synchronize before retrying.');
    }
    if (!results.single.accepted) {
      throw StateError(results.single.message ?? 'Transfer rejected.');
    }
    if (results.single.serverId == null) {
      throw StateError('Unknown transfer result. Synchronize before retrying.');
    }
    return results.single.serverId!;
  }
}
