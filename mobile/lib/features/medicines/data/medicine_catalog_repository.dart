import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:drift/drift.dart';

enum MedicineFilter { all, lowStock, expiring, noBarcode }

class CatalogBatch {
  const CatalogBatch({
    required this.number,
    required this.location,
    required this.quantity,
    required this.price,
    required this.expiry,
    required this.status,
  });
  final String number;
  final String location;
  final FixedDecimal quantity;
  final FixedDecimal price;
  final DateTime? expiry;
  final String status;

  bool sellable(DateTime today) =>
      quantity.isPositive &&
      status == 'active' &&
      (expiry == null || !expiry!.isBefore(today));
}

class CatalogMedicine {
  CatalogMedicine({
    required this.id,
    required this.brand,
    required this.generic,
    required this.strength,
    required this.form,
    required this.barcode,
    required this.code,
    required this.unit,
    required this.today,
    required this.cutoff,
    required this.threshold,
  });
  final String id, brand, generic, strength, form, barcode, code, unit;
  final DateTime today, cutoff;
  final FixedDecimal threshold;
  final List<CatalogBatch> batches = [];

  FixedDecimal get available => batches
      .where((b) => b.sellable(today))
      .fold(FixedDecimal.zero, (sum, b) => sum + b.quantity);
  bool get low => available.compareTo(threshold) <= 0;
  bool get expiring => batches.any(
    (b) => b.sellable(today) && b.expiry != null && b.expiry!.isBefore(cutoff),
  );
  bool get noBarcode => barcode.trim().isEmpty;
  FixedDecimal? get minPrice {
    FixedDecimal? value;
    for (final b in batches.where((b) => b.sellable(today))) {
      if (value == null || b.price.compareTo(value) < 0) value = b.price;
    }
    return value;
  }

  FixedDecimal? get maxPrice {
    FixedDecimal? value;
    for (final b in batches.where((b) => b.sellable(today))) {
      if (value == null || b.price.compareTo(value) > 0) value = b.price;
    }
    return value;
  }

  bool matches(MedicineFilter filter) => switch (filter) {
    MedicineFilter.all => true,
    MedicineFilter.lowStock => low,
    MedicineFilter.expiring => expiring,
    MedicineFilter.noBarcode => noBarcode,
  };
}

class MedicineCatalogPage {
  const MedicineCatalogPage({
    required this.total,
    required this.low,
    required this.expiring,
    required this.noBarcode,
    required this.matching,
    required this.items,
    required this.hasNext,
  });
  final int total, low, expiring, noBarcode, matching;
  final List<CatalogMedicine> items;
  final bool hasNext;
}

/// Exact decimal aggregation across the authorized tenant cache; a single
/// joined read avoids N+1 queries and filters before pagination.
class MedicineCatalogRepository {
  const MedicineCatalogRepository(this.db);
  final PharmacyDatabase db;

  Future<MedicineCatalogPage> load({
    String search = '',
    MedicineFilter filter = MedicineFilter.all,
    String? location,
    required int lowThreshold,
    required int nearExpiryDays,
    int page = 0,
    int pageSize = 30,
    DateTime? now,
  }) async {
    if (page < 0 ||
        pageSize < 1 ||
        pageSize > 100 ||
        lowThreshold < 0 ||
        nearExpiryDays < 0) {
      throw ArgumentError('Invalid catalog parameters.');
    }
    final clock = now ?? DateTime.now();
    final today = DateTime(clock.year, clock.month, clock.day);
    final cutoff = DateTime(
      clock.year,
      clock.month,
      clock.day + nearExpiryDays + 1,
    );
    final threshold = FixedDecimal.parse(lowThreshold.toString());
    final rows = await db
        .customSelect(
          """
      SELECT m.id, m.brand_name, m.generic_name, m.strength, m.dosage_form,
             m.barcode, m.medicine_code, m.sale_unit,
             b.id AS batch_id, b.batch_number, b.stock_location_id,
             b.available_quantity, b.sale_price, b.status, b.expires_at
      FROM local_medicines m
      LEFT JOIN local_inventory_batches b
        ON b.medicine_id = m.id AND b.is_deleted = 0
        @LOCATION@
      WHERE m.is_deleted = 0 AND m.is_active = 1
      ORDER BY m.brand_name COLLATE NOCASE, m.id, b.expires_at IS NULL, b.expires_at, b.id
      """
              .replaceAll(
                '@LOCATION@',
                location == null ? '' : 'AND b.stock_location_id = ?',
              ),
          variables: [if (location != null) Variable<String>(location)],
        )
        .get();
    final map = <String, CatalogMedicine>{};
    for (final row in rows) {
      final id = row.read<String>('id');
      final medicine = map.putIfAbsent(
        id,
        () => CatalogMedicine(
          id: id,
          brand: row.read<String>('brand_name'),
          generic: row.readNullable<String>('generic_name') ?? '',
          strength: row.readNullable<String>('strength') ?? '',
          form: row.readNullable<String>('dosage_form') ?? '',
          barcode: row.readNullable<String>('barcode') ?? '',
          code: row.readNullable<String>('medicine_code') ?? '',
          unit: row.read<String>('sale_unit'),
          today: today,
          cutoff: cutoff,
          threshold: threshold,
        ),
      );
      if (row.readNullable<String>('batch_id') == null) continue;
      final seconds = row.readNullable<int>('expires_at');
      medicine.batches.add(
        CatalogBatch(
          number: row.read<String>('batch_number'),
          location: row.read<String>('stock_location_id'),
          quantity: FixedDecimal.parse(row.read<String>('available_quantity')),
          price: FixedDecimal.parse(row.read<String>('sale_price')),
          expiry: seconds == null
              ? null
              : DateTime.fromMillisecondsSinceEpoch(seconds * 1000),
          status: row.read<String>('status'),
        ),
      );
    }
    final all = map.values;
    final needle = search.trim().toLowerCase();
    final matching = all
        .where(
          (m) =>
              m.matches(filter) &&
              (needle.isEmpty ||
                  [
                    m.brand,
                    m.generic,
                    m.barcode,
                    m.code,
                    m.strength,
                    m.form,
                  ].any((v) => v.toLowerCase().contains(needle))),
        )
        .toList();
    return MedicineCatalogPage(
      total: map.length,
      low: all.where((m) => m.low).length,
      expiring: all.where((m) => m.expiring).length,
      noBarcode: all.where((m) => m.noBarcode).length,
      matching: matching.length,
      items: matching
          .skip(page * pageSize)
          .take(pageSize)
          .toList(growable: false),
      hasNext: matching.length > (page + 1) * pageSize,
    );
  }
}
