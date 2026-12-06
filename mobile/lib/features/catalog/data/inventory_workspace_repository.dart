import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:drift/drift.dart';

enum InventoryExpiryBand { expired, within30, within90, later, unknown }

class InventoryBatchView {
  const InventoryBatchView({
    required this.id,
    required this.medicine,
    required this.unit,
    required this.number,
    required this.location,
    required this.quantity,
    required this.cost,
    required this.price,
    required this.status,
    required this.expiry,
    required this.band,
  });
  final String id, medicine, unit, number, location, status;
  final FixedDecimal quantity, cost, price;
  final DateTime? expiry;
  final InventoryExpiryBand band;
  FixedDecimal get acquisitionValue => quantity.multiply(cost);
}

class ExpiryMetric {
  const ExpiryMetric(this.count, this.value);
  final int count;
  final FixedDecimal value;
}

class InventoryBatchPage {
  const InventoryBatchPage({
    required this.expired,
    required this.within30,
    required this.within90,
    required this.rows,
    required this.total,
    required this.hasNext,
  });
  final ExpiryMetric expired, within30, within90;
  final List<InventoryBatchView> rows;
  final int total;
  final bool hasNext;
}

class StorageSummary {
  const StorageSummary(this.id, this.batches, this.expired, this.blocked);
  final String id;
  final int batches, expired, blocked;
}

/// All values are computed from the tenant cache. No inventory mutation.
class InventoryWorkspaceRepository {
  const InventoryWorkspaceRepository(this.db);
  final PharmacyDatabase db;

  /// Include empty active storage locations and retain legacy batch location
  /// IDs as fallbacks. No rack/shelf names are inferred from IDs.
  Future<Map<String, String>> locationNames() async {
    final rows = await db.customSelect("""
      SELECT id, name FROM local_stock_locations WHERE is_active = 1 AND is_deleted = 0
      UNION ALL
      SELECT DISTINCT b.stock_location_id, b.stock_location_id
      FROM local_inventory_batches b WHERE b.is_deleted = 0
        AND NOT EXISTS (
          SELECT 1 FROM local_stock_locations l
          WHERE l.id = b.stock_location_id AND l.is_active = 1 AND l.is_deleted = 0
        )
      ORDER BY name, id
      """).get();
    return {
      for (final row in rows) row.read<String>('id'): row.read<String>('name'),
    };
  }

  Future<List<InventoryBatchView>> _batches(
    String? location,
    DateTime clock,
  ) async {
    final today = DateTime(clock.year, clock.month, clock.day);
    final d30 = DateTime(today.year, today.month, today.day + 31);
    final d90 = DateTime(today.year, today.month, today.day + 91);
    final rows = await db
        .customSelect(
          """
      SELECT b.id, m.brand_name, m.sale_unit, b.batch_number,
             b.stock_location_id, b.available_quantity, b.purchase_cost,
             b.sale_price, b.status, b.expires_at
      FROM local_inventory_batches b JOIN local_medicines m ON m.id = b.medicine_id
      WHERE b.is_deleted = 0 AND m.is_deleted = 0
      @LOCATION@
      ORDER BY b.expires_at IS NULL, b.expires_at, b.id
      """
              .replaceAll(
                '@LOCATION@',
                location == null ? '' : 'AND b.stock_location_id = ?',
              ),
          variables: [if (location != null) Variable<String>(location)],
        )
        .get();
    return rows.map((row) {
      final seconds = row.readNullable<int>('expires_at');
      final expiry = seconds == null
          ? null
          : DateTime.fromMillisecondsSinceEpoch(seconds * 1000);
      final band = expiry == null
          ? InventoryExpiryBand.unknown
          : expiry.isBefore(today)
          ? InventoryExpiryBand.expired
          : expiry.isBefore(d30)
          ? InventoryExpiryBand.within30
          : expiry.isBefore(d90)
          ? InventoryExpiryBand.within90
          : InventoryExpiryBand.later;
      return InventoryBatchView(
        id: row.read<String>('id'),
        medicine: row.read<String>('brand_name'),
        unit: row.read<String>('sale_unit'),
        number: row.read<String>('batch_number'),
        location: row.read<String>('stock_location_id'),
        status: row.read<String>('status'),
        quantity: FixedDecimal.parse(row.read<String>('available_quantity')),
        cost: FixedDecimal.parse(row.read<String>('purchase_cost')),
        price: FixedDecimal.parse(row.read<String>('sale_price')),
        expiry: expiry,
        band: band,
      );
    }).toList();
  }

  Future<InventoryBatchPage> load({
    String? location,
    String search = '',
    bool expiryOnly = false,
    InventoryExpiryBand? band,
    int page = 0,
    int pageSize = 30,
    DateTime? now,
  }) async {
    if (page < 0 || pageSize < 1 || pageSize > 100) {
      throw ArgumentError('Invalid page');
    }
    final batches = await _batches(location, now ?? DateTime.now());
    final positive = batches.where((b) => b.quantity.isPositive);
    ExpiryMetric metric(bool Function(InventoryBatchView) test) {
      final rows = positive.where(test);
      return ExpiryMetric(
        rows.length,
        rows.fold(FixedDecimal.zero, (sum, b) => sum + b.acquisitionValue),
      );
    }

    final expired = metric((b) => b.band == InventoryExpiryBand.expired);
    final within30 = metric((b) => b.band == InventoryExpiryBand.within30);
    final within90 = metric(
      (b) =>
          b.band == InventoryExpiryBand.within30 ||
          b.band == InventoryExpiryBand.within90,
    );
    final needle = search.trim().toLowerCase();
    final matching = batches.where((b) {
      if (expiryOnly &&
          (!b.quantity.isPositive ||
              ![
                InventoryExpiryBand.expired,
                InventoryExpiryBand.within30,
                InventoryExpiryBand.within90,
              ].contains(b.band))) {
        return false;
      }
      if (band != null &&
          b.band != band &&
          !(band == InventoryExpiryBand.within90 &&
              b.band == InventoryExpiryBand.within30)) {
        return false;
      }
      return needle.isEmpty ||
          [
            b.medicine,
            b.number,
            b.location,
          ].any((v) => v.toLowerCase().contains(needle));
    }).toList();
    return InventoryBatchPage(
      expired: expired,
      within30: within30,
      within90: within90,
      rows: matching.skip(page * pageSize).take(pageSize).toList(),
      total: matching.length,
      hasNext: matching.length > (page + 1) * pageSize,
    );
  }

  Future<List<StorageSummary>> storage({DateTime? now}) async {
    final batches = await _batches(null, now ?? DateTime.now());
    final groups = <String, List<InventoryBatchView>>{
      for (final id in (await locationNames()).keys) id: [],
    };
    for (final b in batches) {
      groups.putIfAbsent(b.location, () => []).add(b);
    }
    return groups.entries.map((entry) {
      final positive = entry.value.where((b) => b.quantity.isPositive);
      return StorageSummary(
        entry.key,
        positive.length,
        positive.where((b) => b.band == InventoryExpiryBand.expired).length,
        positive.where((b) => b.status != 'active').length,
      );
    }).toList()..sort((a, b) => a.id.compareTo(b.id));
  }
}
