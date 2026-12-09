import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

class MobilePaymentReversalApi {
  const MobilePaymentReversalApi(this.transport);
  final MobileSyncTransport transport;

  Future<void> reverse({
    required MobileRegistration user,
    required bool supplier,
    required String paymentId,
    required String partyId,
    required String reason,
  }) async {
    if (!user.supportsPaymentReversal ||
        !user.permissions.contains('accounting.manage') ||
        user.accessExpired ||
        user.serverBusinessDate == null) {
      throw StateError('Synchronize to obtain current reversal authorization.');
    }
    final text = reason.trim();
    if (text.isEmpty || text.length > 500) {
      throw const FormatException(
        'A reason of up to 500 characters is required.',
      );
    }
    final kind = supplier ? 'supplier' : 'customer';
    final key = 'mobile-reversal:$kind:$paymentId';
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
          aggregateId: paymentId,
          eventType: 'mobile.payment.reverse',
          payload: {
            'kind': kind,
            'payment_id': paymentId,
            'party_id': partyId,
            'actor_id': user.userId,
            'business_date': user.serverBusinessDate,
            'reason': text,
          },
        ),
      ],
    );
    if (results.length != 1 || results.single.idempotencyKey != key) {
      throw StateError('Unknown reversal result. Synchronize before retrying.');
    }
    if (!results.single.accepted) {
      throw StateError(results.single.message ?? 'Reversal rejected.');
    }
    if (results.single.serverId != paymentId) {
      throw StateError('Unknown reversal result. Synchronize before retrying.');
    }
  }
}
