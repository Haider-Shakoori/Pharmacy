import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:drift/drift.dart';

class ReturnBatch {
  const ReturnBatch(
    this.id,
    this.locationId,
    this.name,
    this.number,
    this.location,
    this.available,
    this.cost,
  );
  final String id, locationId, name, number, location;
  final FixedDecimal available, cost;
}

class NativeSupplierCreditApi {
  const NativeSupplierCreditApi(this.transport);
  final MobileSyncTransport transport;

  static bool permitted(MobileRegistration user) =>
      user.supportsSupplierCredit &&
      [
        'inventory.adjust',
        'purchases.manage',
        'accounting.manage',
      ].every(user.permissions.contains);

  static Future<List<ReturnBatch>> batches(
    PharmacyDatabase db,
    String supplier,
    String invoice,
  ) async {
    final rows = await db
        .customSelect(
          """
      SELECT b.id,b.stock_location_id,m.brand_name,b.batch_number,COALESCE(l.name,b.stock_location_id) AS location,b.available_quantity,b.purchase_cost
      FROM local_return_provenance i
      JOIN local_return_provenance p ON p.kind='batch' AND p.supplier_id=i.supplier_id AND p.receipt_id=i.receipt_id
      JOIN local_inventory_batches b ON b.id=p.id
      JOIN local_medicines m ON m.id=b.medicine_id
      LEFT JOIN local_stock_locations l ON l.id=b.stock_location_id
      WHERE i.kind='invoice' AND i.id=? AND i.supplier_id=? AND i.receipt_id IS NOT NULL
      AND b.is_deleted=0 AND m.is_deleted=0 AND b.status<>'recalled'
      ORDER BY m.brand_name,b.batch_number,b.id
      """,
          variables: [Variable<String>(invoice), Variable<String>(supplier)],
        )
        .get();
    return rows
        .map(
          (r) => ReturnBatch(
            r.read<String>('id'),
            r.read<String>('stock_location_id'),
            r.read<String>('brand_name'),
            r.read<String>('batch_number'),
            r.read<String>('location'),
            FixedDecimal.parse(r.read<String>('available_quantity')),
            FixedDecimal.parse(r.read<String>('purchase_cost')),
          ),
        )
        .where((b) => b.available.isPositive && b.cost.isPositive)
        .toList();
  }

  Future<String> post({
    required MobileRegistration user,
    required String key,
    required String supplier,
    required String invoice,
    required FixedDecimal due,
    required ReturnBatch batch,
    required String quantity,
    required String reason,
  }) async {
    if (!permitted(user) ||
        user.accessExpired ||
        user.serverBusinessDate == null) {
      throw StateError(
        'Synchronize to obtain current supplier return authorization.',
      );
    }
    final qty = FixedDecimal.parse(quantity);
    final credit = qty.multiply(batch.cost);
    if (!qty.isPositive ||
        qty.compareTo(batch.available) > 0 ||
        !credit.isPositive ||
        credit.compareTo(due) > 0 ||
        reason.trim().isEmpty ||
        reason.trim().length > 200) {
      throw const FormatException(
        'Invalid return quantity, credit amount or reason.',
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
          aggregateId: invoice,
          eventType: 'mobile.supplier.credit_note',
          payload: {
            'idempotency_key': key,
            'actor_id': user.userId,
            'supplier_id': supplier,
            'invoice_id': invoice,
            'batch_id': batch.id,
            'location_id': batch.locationId,
            'quantity': qty.toString(),
            'expected_quantity': batch.available.toString(),
            'expected_due': due.toString(),
            'expected_credit': credit.toString(),
            'business_date': user.serverBusinessDate,
            'reason': reason.trim(),
          },
        ),
      ],
    );
    if (results.length != 1 || results.single.idempotencyKey != key) {
      throw StateError(
        'Unknown credit note result. Synchronize before retrying.',
      );
    }
    final result = results.single;
    if (!result.accepted) {
      throw StateError(result.message ?? 'Supplier credit rejected.');
    }
    if (result.serverId != key) {
      throw StateError(
        'Unknown credit note result. Synchronize before retrying.',
      );
    }
    return key;
  }
}
