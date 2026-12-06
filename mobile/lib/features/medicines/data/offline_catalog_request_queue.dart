import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/features/medicines/domain/medicine_registration_form_state.dart';
import 'package:drift/drift.dart';
import 'package:uuid/uuid.dart';

class CatalogRequestView {
  const CatalogRequestView(this.brand, this.code, this.state, this.error);
  final String brand, code, state;
  final String? error;
}

class OfflineCatalogRequestQueue {
  const OfflineCatalogRequestQueue(this.db);
  final PharmacyDatabase db;

  Future<List<CatalogRequestView>> requests() async {
    final rows = await db
        .customSelect(
          "SELECT brand,code,state,error FROM local_mobile_catalog_requests WHERE state NOT IN ('reflected','archived') ORDER BY created_at DESC LIMIT 50",
        )
        .get();
    return rows
        .map(
          (r) => CatalogRequestView(
            r.read<String>('brand'),
            r.read<String>('code'),
            r.read<String>('state'),
            r.readNullable<String>('error'),
          ),
        )
        .toList();
  }

  Future<String> enqueue({
    required MobileRegistration user,
    required MedicineRegistrationFormState form,
    required Future<void> Function() authorize,
  }) async {
    if (!user.supportsCatalogRequests ||
        !user.permissions.contains('medicines.manage')) {
      throw StateError(
        'Offline catalog request capability or permission is unavailable.',
      );
    }
    final payload = form.validatedSubmission();
    final brand = payload['brand_name'].toString().trim(),
        code = payload['medicine_code'].toString().trim();
    final barcode = payload['barcode']?.toString().trim();
    if (brand.isEmpty) throw const FormatException('Brand name is required.');
    await authorize();
    final key = const Uuid().v4();
    final now = DateTime.now().millisecondsSinceEpoch ~/ 1000;
    return db.transaction(() async {
      final duplicate = await db
          .customSelect(
            """
        SELECT id FROM local_medicines WHERE is_deleted=0 AND
        (LOWER(TRIM(brand_name))=LOWER(?) OR medicine_code=? OR (? IS NOT NULL AND barcode=?))
        LIMIT 1
        """,
            variables: [
              Variable<String>(brand),
              Variable<String>(code),
              Variable<String>(barcode),
              Variable<String>(barcode),
            ],
          )
          .getSingleOrNull();
      if (duplicate != null) {
        throw StateError(
          'Medicine code, brand or barcode already exists in the local catalog.',
        );
      }
      final pending = await db
          .customSelect(
            """
        SELECT id FROM local_mobile_catalog_requests WHERE state NOT IN ('reflected','archived') AND
        (LOWER(TRIM(brand))=LOWER(?) OR code=? OR (? IS NOT NULL AND barcode=?)) LIMIT 1
        """,
            variables: [
              Variable<String>(brand),
              Variable<String>(code),
              Variable<String>(barcode),
              Variable<String>(barcode),
            ],
          )
          .getSingleOrNull();
      if (pending != null) {
        throw StateError(
          'An unresolved request already exists for this medicine.',
        );
      }
      await db.customStatement(
        """
        INSERT INTO local_mobile_catalog_requests(id,actor_id,brand,code,barcode,state,created_at)
        VALUES (?,?,?,?,?,'pending',?)
        """,
        [key, user.userId, brand, code, barcode, now],
      );
      await db.customStatement(
        """
        INSERT INTO sync_outbox_entries(idempotency_key,aggregate_type,aggregate_id,event_type,payload_json,status,attempt_count,created_at,updated_at)
        VALUES (?,'mobile_catalog_request',?,'mobile.medicine.create',?,'pending',0,?,?)
        """,
        [
          key,
          key,
          jsonEncode({
            ...payload,
            'idempotency_key': key,
            'actor_id': user.userId,
          }),
          now,
          now,
        ],
      );
      return key;
    });
  }
}
