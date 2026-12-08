import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

/// Server-authoritative online commands. No local stock or invoice changes
/// before acknowledgement. The caller must preserve the key on an unknown result.
class NativePurchaseCommands {
  const NativePurchaseCommands(this.transport);
  final HttpMobileSyncTransport transport;

  Future<String> submitReturn({
    required MobileRegistration user,
    required MobileBranchScope scope,
    required String branchId,
    required String key,
    required String order,
    required String invoice,
    required String supplier,
    required String receiptLine,
    required String batch,
    required String location,
    required FixedDecimal quantity,
    required FixedDecimal available,
    required FixedDecimal total,
    required FixedDecimal paid,
    required FixedDecimal due,
    required FixedDecimal credit,
    required FixedDecimal inventoryValue,
    required FixedDecimal refund,
    required bool refundableLanded,
    required String settlementMethod,
    required String reason,
    String? refundReference,
  }) async {
    if (!user.supportsPurchaseReturn ||
        !quantity.isPositive ||
        quantity.compareTo(available) > 0 ||
        total - paid != due ||
        !credit.isPositive ||
        credit.compareTo(total) > 0 ||
        inventoryValue.compareTo(credit) < 0 ||
        refund !=
            (credit.compareTo(due) > 0 ? credit - due : FixedDecimal.zero) ||
        !{'bank', 'cash', 'credit'}.contains(settlementMethod) ||
        (refund.isPositive && (refundReference?.trim().isEmpty ?? true))) {
      throw const FormatException(
        'Review the exact supplier return calculation.',
      );
    }
    return _submit(user, scope, branchId, key, invoice, 'purchase.return.v1', {
      'order_id': order,
      'invoice_id': invoice,
      'supplier_id': supplier,
      'receipt_line_id': receiptLine,
      'batch_id': batch,
      'location_id': location,
      'quantity': quantity.toString(),
      'expected_quantity': available.toString(),
      'expected_total': total.toString(),
      'expected_paid': paid.toString(),
      'expected_due': due.toString(),
      'expected_credit': credit.toString(),
      'expected_inventory_value': inventoryValue.toString(),
      'confirmed_refund': refund.toString(),
      'landed_cost_treatment': refundableLanded
          ? 'refundable'
          : 'non_refundable',
      'settlement_method': settlementMethod,
      'refund_reference': refundReference?.trim(),
      'reason': reason.trim(),
    });
  }

  Future<String> submitCorrection({
    required MobileRegistration user,
    required MobileBranchScope scope,
    required String branchId,
    required String key,
    required String order,
    required String invoice,
    required String supplier,
    required String location,
    required List<String> receiptIds,
    required FixedDecimal total,
    required String reason,
  }) async {
    if (!user.supportsPurchaseCorrection ||
        !total.isPositive ||
        receiptIds.isEmpty ||
        receiptIds.toSet().length != receiptIds.length) {
      throw const FormatException('Review the original posted receipts.');
    }
    return _submit(
      user,
      scope,
      branchId,
      key,
      order,
      'purchase.correction.v1',
      {
        'order_id': order,
        'invoice_id': invoice,
        'supplier_id': supplier,
        'location_id': location,
        'expected_total': total.toString(),
        'expected_receipt_ids': [...receiptIds]..sort(),
        'reason': reason.trim(),
      },
    );
  }

  Future<String> _submit(
    MobileRegistration user,
    MobileBranchScope scope,
    String branchId,
    String key,
    String aggregate,
    String type,
    Map<String, dynamic> payload,
  ) async {
    if (user.standalone ||
        !user.releasedProtocol ||
        user.accessExpired ||
        user.serverBusinessDate == null ||
        !scope.matches(user) ||
        !scope.locationsFor(branchId).contains(payload['location_id']) ||
        !RegExp(r'^[0-9a-fA-F-]{36}$').hasMatch(key) ||
        (payload['reason'] as String).isEmpty ||
        (payload['reason'] as String).length > 200) {
      throw StateError('Current branch purchasing authorization is required.');
    }
    final result = await transport.pushBranchCommand(
      registration: user,
      scope: scope,
      branchId: branchId,
      event: SyncOutboxEvent(
        idempotencyKey: key,
        aggregateId: aggregate,
        eventType: type,
        payload: {
          ...payload,
          'idempotency_key': key,
          'actor_id': user.userId,
          'scope_revision': scope.revision,
          'business_date': user.serverBusinessDate,
        },
      ),
    );
    if (!result.accepted || result.serverId == null) {
      throw StateError(result.message ?? 'Purchase command rejected.');
    }
    return result.serverId!;
  }
}
