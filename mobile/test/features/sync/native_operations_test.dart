import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/network/connectivity_monitor.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/features/catalog/data/inventory_workspace_repository.dart';
import 'package:businessos_pharmacy/features/catalog/data/native_stock_transfer_api.dart';
import 'package:businessos_pharmacy/features/finance/data/mobile_payment_reversal_api.dart';
import 'package:businessos_pharmacy/features/settings/data/native_shift_api.dart';
import 'package:businessos_pharmacy/features/sync/application/foreground_sync.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

MobileRegistration user({
  String tenant = 'tenant',
  String token = 'token',
  List<String> permissions = const [
    'accounting.manage',
    'daily_closing.perform',
  ],
}) => MobileRegistration(
  tenantId: tenant,
  tenantName: 'Test',
  activationId: 'a',
  accessToken: token,
  accessExpiresAt: DateTime(2030),
  leaseToken: 'lease',
  leaseExpiresAt: DateTime(2030),
  userId: '1',
  userName: 'Test',
  userEmail: 'test@example.invalid',
  cloudBaseUrl: 'https://tenant.darmaltoon.com',
  permissions: permissions,
  serverBusinessDate: '2026-12-04',
  supportsPaymentReversal: true,
  supportsNativeShifts: true,
  supportsStockTransfers: true,
);

class OfflineMonitor implements ConnectivityMonitor {
  @override
  Future<NetworkLinkState> current() async => NetworkLinkState.offline;
  @override
  Stream<NetworkLinkState> watch() => Stream.value(NetworkLinkState.offline);
}

void main() {
  test('native reversal uses exact tenant, party, payment and deterministic identity', () async {
    var calls = 0;
    final client = MockClient((request) async {
      calls++;
      expect(request.url.host, 'tenant.darmaltoon.com');
      final event =
          ((jsonDecode(request.body) as Map<String, dynamic>)['events'] as List)
                  .single
              as Map<String, dynamic>;
      expect(event['idempotency_key'], 'mobile-reversal:customer:payment');
      expect(event['event_type'], 'mobile.payment.reverse');
      expect(
        (event['payload'] as Map<String, dynamic>)['party_id'],
        'customer',
      );
      expect(
        (event['payload'] as Map<String, dynamic>)['business_date'],
        '2026-12-04',
      );
      return http.Response(
        jsonEncode({
          'data': {
            'results': [
              {
                'idempotency_key': event['idempotency_key'],
                'status': 'accepted',
                'server_id': 'payment',
              },
            ],
          },
        }),
        200,
      );
    });
    addTearDown(client.close);
    final api = MobilePaymentReversalApi(HttpMobileSyncTransport(client));
    await expectLater(
      api.reverse(
        user: user(permissions: []),
        supplier: false,
        paymentId: 'payment',
        partyId: 'customer',
        reason: 'Test',
      ),
      throwsStateError,
    );
    expect(calls, 0);
    await api.reverse(
      user: user(),
      supplier: false,
      paymentId: 'payment',
      partyId: 'customer',
      reason: 'Test',
    );
    expect(calls, 1);
  });
  test('shift accepts exact acknowledgement and rejects negative cash before network', () async {
    var calls = 0;
    final client = MockClient((request) async {
      calls++;
      final event =
          ((jsonDecode(request.body) as Map<String, dynamic>)['events'] as List)
                  .single
              as Map<String, dynamic>;
      expect((event['payload'] as Map<String, dynamic>)['operation'], 'close');
      expect((event['payload'] as Map<String, dynamic>)['cash'], '95.0000');
      expect((event['payload'] as Map<String, dynamic>)['shift_id'], 'shift');
      return http.Response(
        jsonEncode({
          'data': {
            'results': [
              {
                'idempotency_key': event['idempotency_key'],
                'status': 'accepted',
                'server_id': 'shift',
              },
            ],
          },
        }),
        200,
      );
    });
    addTearDown(client.close);
    final api = NativeShiftApi(HttpMobileSyncTransport(client));
    await expectLater(
      api.post(user: user(), key: 'key', cash: '-1', shiftId: 'shift'),
      throwsFormatException,
    );
    expect(calls, 0);
    expect(
      await api.post(user: user(), key: 'key', cash: '95', shiftId: 'shift'),
      'shift',
    );
    expect(calls, 1);
  });
  test('session token refresh keeps the same tenant database scope', () async {
    var registered = user();
    final container = ProviderContainer(
      overrides: [
        mobileRegistrationProvider.overrideWith((ref) async => registered),
      ],
    );
    addTearDown(container.dispose);
    final listener = container.listen(localDatabaseScopeProvider, (_, _) {});
    addTearDown(listener.close);
    final first = await container.read(localDatabaseScopeProvider.future);
    registered = user(token: 'renewed');
    container.invalidate(mobileRegistrationProvider);
    await container.read(mobileRegistrationProvider.future);
    final second = await container.read(localDatabaseScopeProvider.future);
    expect(identical(first, second), isTrue);
    registered = user(tenant: 'another');
    container.invalidate(mobileRegistrationProvider);
    await container.read(mobileRegistrationProvider.future);
    expect(
      (await container.read(localDatabaseScopeProvider.future)).storageKey,
      'another',
    );
  });
  test('transfer submits exact batch and reviewed quantity, rejects same location locally', () async {
    var calls = 0;
    final client = MockClient((request) async {
      calls++;
      final event =
          ((jsonDecode(request.body) as Map<String, dynamic>)['events'] as List)
                  .single
              as Map<String, dynamic>;
      final payload = event['payload'] as Map<String, dynamic>;
      expect(payload['batch_id'], 'batch');
      expect(payload['expected_quantity'], '20.0000');
      expect(payload['quantity'], '5.0000');
      return http.Response(
        jsonEncode({
          'data': {
            'results': [
              {
                'idempotency_key': event['idempotency_key'],
                'status': 'accepted',
                'server_id': 'destination-batch',
              },
            ],
          },
        }),
        200,
      );
    });
    addTearDown(client.close);
    final api = NativeStockTransferApi(HttpMobileSyncTransport(client));
    final batch = InventoryBatchView(
      id: 'batch',
      medicine: 'Medicine',
      unit: 'tablet',
      number: 'LOT',
      location: 'source',
      quantity: FixedDecimal.parse('20'),
      cost: FixedDecimal.parse('4'),
      price: FixedDecimal.parse('10'),
      status: 'active',
      expiry: null,
      band: InventoryExpiryBand.unknown,
    );
    final actor = user(permissions: ['inventory.manage', 'inventory.adjust']);
    await expectLater(
      api.post(
        user: actor,
        key: 'key',
        batch: batch,
        destination: 'source',
        quantity: '5',
        reason: 'Transfer',
      ),
      throwsFormatException,
    );
    expect(calls, 0);
    expect(
      await api.post(
        user: actor,
        key: 'key',
        batch: batch,
        destination: 'destination',
        quantity: '5',
        reason: 'Transfer',
      ),
      'destination-batch',
    );
    expect(calls, 1);
  });

  testWidgets('foreground scheduler disposes cleanly offline', (tester) async {
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          mobileRegistrationProvider.overrideWith((ref) async => null),
          connectivityMonitorProvider.overrideWithValue(OfflineMonitor()),
        ],
        child: const ForegroundSync(child: SizedBox()),
      ),
    );
    await tester.pump(const Duration(minutes: 2));
    await tester.pumpWidget(const SizedBox.shrink());
    expect(tester.takeException(), isNull);
  });
}
