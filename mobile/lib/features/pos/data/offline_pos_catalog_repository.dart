import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:drift/drift.dart';

class OfflinePosCatalogRepository {
  const OfflinePosCatalogRepository(this._database);

  final PharmacyDatabase _database;

  Future<List<String>> stockLocationIds() async {
    final List<QueryRow> rows = await _database.customSelect('''
      SELECT DISTINCT stock_location_id
      FROM local_inventory_batches
      WHERE is_deleted = 0
        AND status = 'active'
      ORDER BY stock_location_id
      ''').get();

    return rows
        .map((QueryRow row) => row.read<String>('stock_location_id'))
        .toList(growable: false);
  }

  Future<List<OfflinePosCatalogItem>> search({
    required String stockLocationId,
    String query = '',
    int limit = 30,
    int offset = 0,
    String? medicineId,
    bool frequent = false,
    int? lowStockThreshold,
  }) async {
    if (limit < 1 || limit > 500) {
      throw RangeError.range(limit, 1, 500, 'limit');
    }
    if (offset < 0 || offset > 100000) {
      throw RangeError.range(offset, 0, 100000, 'offset');
    }
    if (stockLocationId.trim().isEmpty) {
      throw const FormatException('Stock location is required.');
    }
    final String locationId = stockLocationId.trim();
    final String needle = query.trim();
    // Escape LIKE metacharacters so a literal search cannot become a wildcard.
    final String escapedNeedle = needle
        .replaceAll(r'\', r'\\')
        .replaceAll('%', r'\%')
        .replaceAll('_', r'\_');
    final String pattern = '%$escapedNeedle%';

    final medicineQuery = _database.select(_database.localMedicines)
      ..where(
        (table) =>
            table.isActive.equals(true) &
            table.isDeleted.equals(false) &
            (needle.isEmpty
                ? const Constant<bool>(true)
                : table.brandName.like(pattern, escapeChar: r'\') |
                      table.genericName.like(pattern, escapeChar: r'\') |
                      table.medicineCode.like(pattern, escapeChar: r'\') |
                      table.barcode.like(pattern, escapeChar: r'\')) &
            (medicineId == null
                ? const Constant<bool>(true)
                : table.id.equals(medicineId)),
      )
      ..orderBy([
        (table) => OrderingTerm(expression: table.brandName),
        (table) => OrderingTerm(expression: table.id),
      ]);

    Stream<LocalMedicine> candidates() async* {
      if (!frequent) {
        const pageSize = 64;
        for (var start = 0; ; start += pageSize) {
          final page = await (medicineQuery..limit(pageSize, offset: start))
              .get();
          yield* Stream.fromIterable(page);
          if (page.length < pageSize) return;
        }
      }
      final medicines = await medicineQuery.get();
      final counts = await _database
          .customSelect(
            """
        SELECT line.medicine_id, COUNT(*) AS uses
        FROM local_sale_lines line JOIN local_sales sale
          ON sale.local_id = line.sale_local_id
        WHERE sale.status = 'completed' AND sale.stock_location_id = ?
        GROUP BY line.medicine_id
        """,
            variables: <Variable<Object>>[Variable<String>(locationId)],
          )
          .get();
      final scores = <String, int>{
        for (final row in counts)
          row.read<String>('medicine_id'): row.read<int>('uses'),
      };
      medicines.removeWhere((medicine) => !scores.containsKey(medicine.id));
      medicines.sort((a, b) {
        final order = (scores[b.id] ?? 0).compareTo(scores[a.id] ?? 0);
        if (order != 0) return order;
        final nameOrder = a.brandName.compareTo(b.brandName);
        return nameOrder == 0 ? a.id.compareTo(b.id) : nameOrder;
      });
      yield* Stream.fromIterable(medicines);
    }

    // Use one expiry boundary for the whole search, including large catalogs.
    final DateTime now = DateTime.now();
    final DateTime startOfToday = DateTime(now.year, now.month, now.day);
    final List<OfflinePosCatalogItem> results = <OfflinePosCatalogItem>[];

    var skipped = 0;
    await for (final medicine in candidates()) {
      final batchQuery = _database.select(_database.localInventoryBatches)
        ..where(
          (table) =>
              table.medicineId.equals(medicine.id) &
              table.stockLocationId.equals(locationId) &
              table.status.equals('active') &
              table.isDeleted.equals(false),
        );

      final batches = await batchQuery.get();
      batches.sort((a, b) {
        final DateTime? left = a.expiresAt;
        final DateTime? right = b.expiresAt;

        int byCreated() {
          final ac = a.serverCreatedAt;
          final bc = b.serverCreatedAt;
          if (ac == null && bc != null) return 1;
          if (ac != null && bc == null) return -1;
          final order = ac == null ? 0 : ac.compareTo(bc!);
          return order != 0 ? order : a.id.compareTo(b.id);
        }

        if (left == null && right == null) {
          return byCreated();
        }
        if (left == null) {
          return 1;
        }
        if (right == null) {
          return -1;
        }

        final int byExpiry = left.compareTo(right);
        return byExpiry != 0 ? byExpiry : byCreated();
      });

      FixedDecimal available = FixedDecimal.zero;
      FixedDecimal? salePrice;
      final previews = <PosBatchPreview>[];
      for (final batch in batches) {
        final FixedDecimal quantity = FixedDecimal.parse(
          batch.availableQuantity,
        );
        if (!quantity.isPositive) {
          continue;
        }

        final DateTime? expiry = batch.expiresAt;
        if (expiry != null && expiry.isBefore(startOfToday)) {
          continue;
        }

        available += quantity;
        previews.add(
          PosBatchPreview(
            number: batch.batchNumber,
            available: quantity,
            expiresAt: expiry,
          ),
        );
        salePrice ??= FixedDecimal.parse(batch.salePrice);
      }

      if (!available.isPositive || salePrice == null) {
        continue;
      }

      if (lowStockThreshold != null &&
          available.compareTo(
                FixedDecimal.parse(lowStockThreshold.toString()),
              ) >
              0) {
        continue;
      }
      if (skipped < offset) {
        skipped++;
        continue;
      }
      results.add(
        OfflinePosCatalogItem(
          medicineId: medicine.id,
          brandName: medicine.brandName,
          genericName: medicine.genericName,
          prescriptionRequired: medicine.prescriptionRequired,
          saleUnit: medicine.saleUnit,
          stockLocationId: locationId,
          salePrice: salePrice,
          availableQuantity: available,
          batches: List.unmodifiable(previews),
        ),
      );
      if (results.length >= limit) {
        break;
      }
    }

    return results;
  }
}
