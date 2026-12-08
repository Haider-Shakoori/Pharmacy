import 'dart:convert';

import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:drift/drift.dart';
import 'package:uuid/uuid.dart';

class HeldSale {
  const HeldSale({
    required this.key,
    required this.location,
    required this.lines,
    required this.createdAt,
    this.customerId,
  });
  final String key;
  final String location;
  final List<OfflinePosLineInput> lines;
  final int createdAt;
  final String? customerId;
}

/// Device-local, tenant database and cashier scoped. Holding a cart does not
/// write sales, payments, inventory or the sync outbox.
class HeldSaleRepository {
  HeldSaleRepository(this.database, String cashier)
    : prefix = 'pos.held.v1:${base64Url.encode(utf8.encode(cashier))}:';

  final PharmacyDatabase database;
  final String prefix;

  Future<List<HeldSale>> list() async {
    final rows = await database
        .customSelect(
          'SELECT key, value, updated_at FROM app_metadata WHERE substr(key, 1, ?) = ? ORDER BY updated_at DESC, key',
          variables: <Variable<Object>>[
            Variable<int>(prefix.length),
            Variable<String>(prefix),
          ],
        )
        .get();
    return rows
        .map((row) {
          final data =
              jsonDecode(row.read<String>('value')) as Map<String, dynamic>;
          final rawLines = data['lines'] as List<dynamic>;
          return HeldSale(
            key: row.read<String>('key'),
            location: data['location'] as String,
            createdAt: row.read<int>('updated_at'),
            customerId: data['customer'] as String?,
            lines: rawLines
                .map((raw) {
                  final line = raw as Map<String, dynamic>;
                  return OfflinePosLineInput(
                    medicineId: line['id'] as String,
                    quantity: line['quantity'] as String,
                    unitPrice: line['price'] as String,
                    discountAmount: line['discount'] as String,
                  );
                })
                .toList(growable: false),
          );
        })
        .toList(growable: false);
  }

  Future<void> hold(
    String location,
    List<OfflinePosLineInput> lines, {
    String? customerId,
  }) async {
    if (location.trim().isEmpty || lines.isEmpty || lines.length > 100) {
      throw const FormatException('Invalid held sale.');
    }
    final key = prefix + const Uuid().v4();
    final data = jsonEncode({
      'location': location,
      'customer': customerId,
      'lines': [
        for (final line in lines)
          {
            'id': line.medicineId,
            'quantity': line.quantity,
            'price': line.unitPrice,
            'discount': line.discountAmount,
          },
      ],
    });
    await database.customStatement(
      'INSERT INTO app_metadata (key, value, updated_at) VALUES (?, ?, ?)',
      [key, data, DateTime.now().millisecondsSinceEpoch ~/ 1000],
    );
  }

  Future<bool> remove(String key) async {
    if (!key.startsWith(prefix)) {
      throw const FormatException('Invalid held sale owner.');
    }
    final count = await database.customUpdate(
      'DELETE FROM app_metadata WHERE key = ?',
      variables: [Variable<String>(key)],
      updates: {database.appMetadata},
    );
    return count == 1;
  }
}
