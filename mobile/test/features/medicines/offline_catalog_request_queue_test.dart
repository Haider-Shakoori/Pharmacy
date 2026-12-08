import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/medicines/data/offline_catalog_request_queue.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_fields.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_form_state.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_handoff.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_scan_review.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  final registration = MobileRegistration(
    tenantId: 'tenant',
    cloudBaseUrl: 'https://tenant.darmaltoon.com',
    tenantName: 'Test',
    activationId: 'activation',
    accessToken: 'token',
    accessExpiresAt: DateTime.now().add(const Duration(hours: 1)),
    leaseToken: 'lease',
    leaseExpiresAt: DateTime.now().add(const Duration(hours: 1)),
    userId: 'user',
    userName: 'Pharmacist',
    userEmail: 'test@example.test',
    permissions: const <String>['medicines.manage'],
    supportsCatalogRequests: true,
  );
  final handoff = MedicineRegistrationHandoff.prepare(
    reviewed: const ReviewedMedicineScan(
      brandName: 'Example',
      genericName: null,
      strength: null,
      dosageForm: null,
      barcode: null,
    ),
    duplicateCheckCompleted: true,
    possibleDuplicates: const <String>[],
  );
  final form = MedicineRegistrationFormState(
    handoff: handoff,
    fields: const MedicineRegistrationFields(
      medicineCode: 'TEST-001',
      purchaseUnit: 'pack',
      saleUnit: 'unit',
      unitsPerPurchaseUnit: 10,
      reorderLevel: 0,
      prescriptionRequired: false,
      batchTrackingRequired: true,
      expiryTrackingRequired: true,
    ),
    pharmacistApproved: true,
  );
  test('offline create is durable, duplicate guarded and not a sellable local medicine until pull', () async {
    final db = PharmacyDatabase(NativeDatabase.memory());
    addTearDown(db.close);
    final queue = OfflineCatalogRequestQueue(db);
    final sync = MobileSyncRepository(db);
    Future<String> enqueue() =>
        queue.enqueue(user: registration, form: form, authorize: () async {});
    final key = await enqueue();
    await expectLater(enqueue(), throwsStateError);
    expect(
      await db.customSelect('SELECT * FROM local_medicines').get(),
      isEmpty,
    );
    expect(await sync.pendingOutbox(allowCatalogRequests: false), isEmpty);
    final events = await sync.pendingOutbox();
    await sync.markSending(events);
    await sync.acknowledge(
      events.single,
      SyncPushResult(idempotencyKey: key, status: 'accepted', serverId: 'm'),
    );
    expect((await queue.requests()).single.state, 'accepted');
    await sync.applyPullPage(
      const SyncPullPage(
        stream: 'medicines',
        data: [
          {
            'id': 'm',
            'brand_name': 'Example',
            'medicine_code': 'TEST-001',
            'sale_unit': 'unit',
            'server_updated_at': '2026-12-04T00:00:00Z',
          },
        ],
        nextCursor: 'cursor',
        hasMore: false,
      ),
    );
    expect(await queue.requests(), isEmpty);
    expect(
      await db.customSelect('SELECT * FROM local_medicines').get(),
      hasLength(1),
    );
  });
}
