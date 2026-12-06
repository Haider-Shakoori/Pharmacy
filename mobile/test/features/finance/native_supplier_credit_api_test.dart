import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/features/finance/data/native_supplier_credit_api.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  test('exact receipt provenance filters unrelated batches and submits reviewed credit', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    await db.customStatement(
      "INSERT INTO local_medicines(id,brand_name) VALUES('m','Medicine')",
    );
    await db.customStatement(
      "INSERT INTO local_inventory_batches(id,medicine_id,stock_location_id,batch_number,available_quantity,purchase_cost,sale_price) VALUES('b','m','l','LOT','20','4','10'),('other','m','l','OTHER','20','4','10')",
    );
    await db.customStatement(
      "INSERT INTO local_return_provenance(kind,id,supplier_id,receipt_id,server_updated_at) VALUES ('invoice','i','s','r',1),('batch','b','s','r',1),('batch','other','s','other-receipt',1)",
    );
    final batch = (await NativeSupplierCreditApi.batches(db, 's', 'i')).single;
    expect(batch.id, 'b');
    expect(await NativeSupplierCreditApi.batches(db, 'other', 'i'), isEmpty);
    var calls = 0;
    final client = MockClient((req) async {
      calls++;
      final event =
          ((jsonDecode(req.body) as Map<String, dynamic>)['events'] as List)
                  .single
              as Map<String, dynamic>;
      final payload = event['payload'] as Map<String, dynamic>;
      expect(payload['expected_credit'], '20.0000');
      expect(payload['expected_due'], '80.0000');
      expect(payload['batch_id'], 'b');
      return http.Response(
        jsonEncode({
          'data': {
            'results': [
              {
                'idempotency_key': 'key',
                'status': 'accepted',
                'server_id': 'key',
              },
            ],
          },
        }),
        200,
      );
    });
    addTearDown(client.close);
    final user = MobileRegistration(
      tenantId: 'tenant',
      tenantName: 'Test',
      activationId: 'a',
      accessToken: 'cloud',
      accessExpiresAt: DateTime.now().add(const Duration(hours: 1)),
      leaseToken: 'lease',
      leaseExpiresAt: DateTime.now().add(const Duration(hours: 1)),
      userId: '1',
      userName: 'Test',
      userEmail: 'test@example.invalid',
      permissions: [
        'inventory.adjust',
        'purchases.manage',
        'accounting.manage',
      ],
      cloudBaseUrl: 'https://tenant.darmaltoon.com',
      serverBusinessDate: '2026-12-04',
      supportsSupplierCredit: true,
    );
    final api = NativeSupplierCreditApi(HttpMobileSyncTransport(client));
    await expectLater(
      api.post(
        user: user,
        key: 'key',
        supplier: 's',
        invoice: 'i',
        due: FixedDecimal.parse('10'),
        batch: batch,
        quantity: '5',
        reason: 'Return',
      ),
      throwsFormatException,
    );
    expect(calls, 0);
    expect(
      await api.post(
        user: user,
        key: 'key',
        supplier: 's',
        invoice: 'i',
        due: FixedDecimal.parse('80'),
        batch: batch,
        quantity: '5',
        reason: 'Return',
      ),
      'key',
    );
    expect(calls, 1);
  });
}
