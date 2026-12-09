import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';

/// Existing wire methods only. Bank means externally confirmed bank/card
/// payment, not an integrated card terminal authorization.
enum PosTender { cash, bank, mobile, split, credit }

class PosPaymentPlan {
  const PosPaymentPlan(this.payments, this.change);
  final List<OfflinePosPaymentInput> payments;
  final FixedDecimal change;

  static PosPaymentPlan calculate({
    required PosTender tender,
    required FixedDecimal total,
    required String cash,
    required String bank,
    required String mobile,
  }) {
    if (!total.isPositive) {
      throw const FormatException('Positive total required.');
    }
    if (tender == PosTender.credit) {
      return PosPaymentPlan([
        OfflinePosPaymentInput(method: 'credit', amount: total.toString()),
      ], FixedDecimal.zero);
    }
    final inputs = <(String, String)>[
      if (tender == PosTender.cash || tender == PosTender.split) ('cash', cash),
      if (tender == PosTender.bank || tender == PosTender.split) ('bank', bank),
      if (tender == PosTender.mobile || tender == PosTender.split)
        ('mobile', mobile),
    ];
    var received = FixedDecimal.zero;
    var cashReceived = FixedDecimal.zero;
    final payments = <OfflinePosPaymentInput>[];
    for (final (method, raw) in inputs) {
      final amount = FixedDecimal.parse(raw.trim().isEmpty ? '0' : raw);
      if (amount.isNegative) throw const FormatException('Negative payment.');
      if (amount.isZero) continue;
      received += amount;
      if (method == 'cash') cashReceived += amount;
      payments.add(
        OfflinePosPaymentInput(method: method, amount: amount.toString()),
      );
    }
    if (payments.isEmpty || received.compareTo(total) < 0) {
      throw const FormatException('Insufficient payment.');
    }
    final change = received - total;
    if (change.compareTo(cashReceived) > 0) {
      throw const FormatException('Non-cash overpayment.');
    }
    return PosPaymentPlan(List.unmodifiable(payments), change);
  }
}
