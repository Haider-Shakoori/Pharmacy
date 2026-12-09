import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

class NativeShiftApi {
  const NativeShiftApi(this.transport);
  final MobileSyncTransport transport;
  Future<String> post({
    required MobileRegistration user,
    required String key,
    required String cash,
    String? location,
    String? shiftId,
    String? notes,
    bool finalize = false,
  }) async {
    if ((user.cashierShiftsEnabled == false && shiftId == null) ||
        !user.supportsNativeShifts ||
        (finalize && !user.supportsDailyClosing) ||
        !user.permissions.contains('daily_closing.perform') ||
        user.accessExpired ||
        user.serverBusinessDate == null) {
      throw StateError('Synchronize to obtain current shift authorization.');
    }
    if ((location == null) == (shiftId == null) ||
        (finalize && location == null)) {
      throw const FormatException('Select one shift or location.');
    }
    final amount = FixedDecimal.parse(cash);
    if (amount.isNegative) {
      throw const FormatException('Cash cannot be negative.');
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
          aggregateId: shiftId ?? key,
          eventType: 'mobile.cashier.shift',
          payload: {
            'idempotency_key': key,
            'actor_id': user.userId,
            'operation': finalize
                ? 'finalize'
                : (shiftId == null ? 'open' : 'close'),
            'business_date': user.serverBusinessDate,
            'cash': amount.toString(),
            'stock_location_id': ?location,
            'shift_id': ?shiftId,
            'notes': ?notes,
          },
        ),
      ],
    );
    if (results.length != 1 || results.single.idempotencyKey != key) {
      throw StateError('Unknown shift result. Synchronize before retrying.');
    }
    final result = results.single;
    if (!result.accepted) {
      throw StateError(result.message ?? 'Shift request rejected.');
    }
    if (result.serverId == null ||
        (shiftId != null && result.serverId != shiftId)) {
      throw StateError('Unknown shift result. Synchronize before retrying.');
    }
    return result.serverId!;
  }
}
