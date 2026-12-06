import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:drift/drift.dart';
import 'package:uuid/uuid.dart';

class StandalonePosting {
  const StandalonePosting(
    this.account,
    this.amount, {
    this.credit = false,
    this.party,
    this.location,
  });
  final String account;
  final FixedDecimal amount;
  final bool credit;
  final String? party, location;
}

/// Only used inside transactions of the isolated, locally authoritative DB.
class StandaloneLedger {
  const StandaloneLedger(this.db);
  final PharmacyDatabase db;

  static String identity(MobileRegistration u) =>
      jsonEncode([u.tenantId, u.deviceId, u.userId]);
  static String date(DateTime now) =>
      '${now.year.toString().padLeft(4, "0")}-${now.month.toString().padLeft(2, "0")}-${now.day.toString().padLeft(2, "0")}';

  Future<void> assertAuthority(String expected) async {
    final row = await db
        .customSelect(
          "SELECT value FROM app_metadata WHERE key='standalone.identity'",
        )
        .getSingleOrNull();
    if (row?.read<String>('value') != expected) {
      throw StateError(
        'This database is not the enrolled standalone authority.',
      );
    }
  }

  Future<void> assertOpenDay(
    String location,
    String day, {
    bool requireShift = false,
    String? actor,
  }) async {
    final closed = await db
        .customSelect(
          "SELECT id FROM local_report_closings WHERE location_id=? AND business_date=? AND status IN ('finalized','approved') AND is_deleted=0",
          variables: [Variable<String>(location), Variable<String>(day)],
        )
        .getSingleOrNull();
    if (closed != null) {
      throw StateError('The local business day is finalized.');
    }
    if (requireShift) {
      final open = await db
          .customSelect(
            "SELECT id FROM local_cashier_shift_cache WHERE location_id=? AND business_date=? AND user_id=? AND status='open' AND is_deleted=0",
            variables: [
              Variable<String>(location),
              Variable<String>(day),
              Variable<String>(actor!),
            ],
          )
          .getSingleOrNull();
      if (open == null) throw StateError('Open a local cashier shift first.');
    }
  }

  Future<void> post({
    required String id,
    required String type,
    required String day,
    required String location,
    required String actor,
    required DateTime now,
    required List<StandalonePosting> postings,
    String? reason,
  }) async {
    final lines = postings.where((p) => !p.amount.isZero).toList();
    if (lines.any((p) => p.amount.isNegative)) {
      throw StateError('Negative journal amount.');
    }
    final debit = lines
        .where((p) => !p.credit)
        .fold(FixedDecimal.zero, (s, p) => s + p.amount);
    final credit = lines
        .where((p) => p.credit)
        .fold(FixedDecimal.zero, (s, p) => s + p.amount);
    if (debit != credit) throw StateError('Unbalanced local journal entry.');
    for (var i = 0; i < lines.length; i++) {
      final p = lines[i];
      await db.customStatement(
        'INSERT INTO local_standalone_journal(entry_id,line_no,source_type,business_date,location_id,actor_id,account,debit,credit,counterparty_id,created_at,reason) VALUES (?,?,?,?,?,?,?,?,?,?,?,?)',
        [
          id,
          i,
          type,
          day,
          p.location ?? location,
          actor,
          p.account,
          p.credit ? '0.0000' : p.amount.toString(),
          p.credit ? p.amount.toString() : '0.0000',
          p.party,
          now.millisecondsSinceEpoch,
          reason,
        ],
      );
    }
  }

  static String paymentAccount(String method) => switch (method) {
    'cash' => 'cash_on_hand',
    'bank' => 'bank',
    'mobile' => 'mobile_money',
    _ => throw const FormatException('Unsupported payment method.'),
  };

  Future<void> movement({
    required String batch,
    required String medicine,
    required String location,
    required String type,
    required FixedDecimal delta,
    required FixedDecimal after,
    required String source,
    required DateTime now,
  }) async {
    await db.customStatement(
      'INSERT INTO local_stock_movement_history(id,batch_id,medicine_id,location_id,type,delta,balance,source_id,occurred_at,is_deleted,server_updated_at) VALUES (?,?,?,?,?,?,?,?,?,0,?)',
      [
        const Uuid().v4(),
        batch,
        medicine,
        location,
        type,
        delta.toString(),
        after.toString(),
        source,
        now.toUtc().toIso8601String(),
        now.millisecondsSinceEpoch ~/ 1000,
      ],
    );
  }
}
