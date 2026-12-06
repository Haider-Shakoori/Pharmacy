import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:drift/drift.dart';

class ShiftSummary {
  const ShiftSummary({
    required this.complete,
    required this.asOf,
    required this.open,
  });
  final bool complete;
  final DateTime? asOf;
  final List<OpenShift> open;
}

class OpenShift {
  const OpenShift(this.id, this.location, this.businessDate, this.openedAt);
  final String id, location, businessDate;
  final DateTime? openedAt;
}

class ShiftRepository {
  const ShiftRepository(this.db);
  final PharmacyDatabase db;
  Future<ShiftSummary> forUser(String userId) => db.transaction(() async {
    final coverage = await db
        .customSelect(
          "SELECT value,updated_at FROM app_metadata WHERE key='finance.complete.v1:cashier_shifts'",
        )
        .getSingleOrNull();
    final rows = await db
        .customSelect(
          """
      SELECT s.id,COALESCE(l.name,s.location_id) AS location,s.business_date,s.opened_at
      FROM local_cashier_shift_cache s
      LEFT JOIN local_stock_locations l ON l.id=s.location_id AND l.is_deleted=0
      WHERE s.is_deleted=0 AND s.status='open' AND s.user_id=?
      ORDER BY s.opened_at DESC,s.id
      """,
          variables: [Variable<String>(userId)],
        )
        .get();
    return ShiftSummary(
      complete: coverage?.read<String>('value') == '1',
      asOf: coverage == null
          ? null
          : DateTime.fromMillisecondsSinceEpoch(
              coverage.read<int>('updated_at') * 1000,
            ),
      open: rows
          .map(
            (r) => OpenShift(
              r.read<String>('id'),
              r.read<String>('location'),
              r.read<String>('business_date'),
              DateTime.tryParse(r.readNullable<String>('opened_at') ?? '')
                  ?.toLocal(),
            ),
          )
          .toList(),
    );
  });
}
