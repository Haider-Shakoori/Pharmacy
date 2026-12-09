import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';

/// Exact cumulative half-up allocation matching Laravel. Checkout callers
/// must separately enforce authorization, tender policy, and atomic persistence.
class WalkInTotalAllocator {
  static List<FixedDecimal> distribute(
    List<FixedDecimal> weights,
    FixedDecimal extra,
  ) {
    final units = weights.map(_units).toList(growable: false);
    final extraUnits = _units(extra);
    final total = units.fold(BigInt.zero, (sum, value) => sum + value);
    if (extraUnits > BigInt.zero && total == BigInt.zero) {
      throw const FormatException('A positive allocation base is required.');
    }
    var cumulative = BigInt.zero;
    var assigned = BigInt.zero;
    final result = <FixedDecimal>[];
    for (final weight in units) {
      cumulative += weight;
      final next = total == BigInt.zero
          ? BigInt.zero
          : (BigInt.two * extraUnits * cumulative + total) ~/
                (BigInt.two * total);
      result.add(_decimal(next - assigned));
      assigned = next;
    }
    return List.unmodifiable(result);
  }

  /// Rounded unit price for a display/receipt line; the exact line total
  /// remains authoritative.
  static FixedDecimal unitPrice(FixedDecimal gross, FixedDecimal quantity) {
    final denominator = _units(quantity);
    if (denominator == BigInt.zero) {
      throw const FormatException('Positive quantity required.');
    }
    final numerator = _units(gross) * FixedDecimal.factor;
    return _decimal(
      (BigInt.two * numerator + denominator) ~/ (BigInt.two * denominator),
    );
  }

  static BigInt _units(FixedDecimal value) {
    if (value.isNegative) {
      throw const FormatException('Allocation amounts cannot be negative.');
    }
    return BigInt.parse(value.toString().replaceAll('.', ''));
  }

  static FixedDecimal _decimal(BigInt units) {
    final whole = units ~/ FixedDecimal.factor;
    final fraction = (units % FixedDecimal.factor).toString().padLeft(
      FixedDecimal.scale,
      '0',
    );
    return FixedDecimal.parse('$whole.$fraction');
  }
}
