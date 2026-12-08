import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';

/// The web purchase-return contract uses cumulative differences at four
/// decimal places, including bonus stock and separately retained landed cost.
class PurchaseReturnCalculator {
  const PurchaseReturnCalculator._();

  static final _factor = BigInt.from(10000);
  static final _extraScale = BigInt.from(100000000);

  static BigInt _units(FixedDecimal value) {
    if (value.isNegative) {
      throw const FormatException('Negative purchase return component.');
    }
    return BigInt.parse(value.toString().replaceAll('.', ''));
  }

  static BigInt _round(BigInt n, BigInt d) =>
      (BigInt.two * n + d) ~/ (BigInt.two * d);

  static FixedDecimal _amount(BigInt units) => FixedDecimal.parse(
    '${units ~/ _factor}.${(units % _factor).toString().padLeft(4, '0')}',
  );

  static PurchaseReturnComponents calculate({
    required FixedDecimal received,
    required FixedDecimal bonus,
    required FixedDecimal ordered,
    required FixedDecimal unitCost,
    required FixedDecimal discount,
    required FixedDecimal landed,
    required FixedDecimal alreadyReturned,
    required FixedDecimal quantity,
    required bool refundableLanded,
  }) {
    final r = _units(received);
    final b = _units(bonus);
    final o = _units(ordered);
    final cost = _units(unitCost);
    final d = _units(discount);
    final l = _units(landed);
    final before = _units(alreadyReturned);
    final q = _units(quantity);
    final physical = r + b;
    final after = before + q;
    if (r <= BigInt.zero ||
        o <= BigInt.zero ||
        r > o ||
        q <= BigInt.zero ||
        after > physical) {
      throw const FormatException('Invalid return quantity allocation.');
    }

    final gross12 = r * cost * _factor;
    final discount12 = _round(d * r * _extraScale, o);
    final landed12 = _round(l * r * _extraScale, o);
    BigInt allocate(BigInt value) =>
        _round(value * after, physical * _extraScale) -
        _round(value * before, physical * _extraScale);

    final gross = allocate(gross12);
    final disc = allocate(discount12);
    final land = allocate(landed12);
    final inventory = gross - disc + land;
    final retained = refundableLanded ? BigInt.zero : land;
    final credit = inventory - retained;
    if (inventory.isNegative || credit.isNegative) {
      throw const FormatException('Invalid allocated return value.');
    }
    return PurchaseReturnComponents(
      subtotal: _amount(gross),
      discount: _amount(disc),
      landed: _amount(land),
      inventoryValue: _amount(inventory),
      refundableLanded: _amount(land - retained),
      retainedLanded: _amount(retained),
      supplierCredit: _amount(credit),
    );
  }

  static PurchaseReturnSettlement settle({
    required FixedDecimal total,
    required FixedDecimal paid,
    required FixedDecimal returned,
  }) {
    final t = _units(total);
    final p = _units(paid);
    final r = _units(returned);
    if (p > t || r > t) {
      throw const FormatException('Invalid purchase return settlement.');
    }
    final raw = r - (t - p);
    final excess = raw.isNegative ? BigInt.zero : raw;
    return PurchaseReturnSettlement(
      excess: _amount(excess),
      total: _amount(t - r),
      paid: _amount(p - excess),
      due: _amount(t - r - p + excess),
    );
  }
}

class PurchaseReturnComponents {
  const PurchaseReturnComponents({
    required this.subtotal,
    required this.discount,
    required this.landed,
    required this.inventoryValue,
    required this.refundableLanded,
    required this.retainedLanded,
    required this.supplierCredit,
  });

  final FixedDecimal subtotal;
  final FixedDecimal discount;
  final FixedDecimal landed;
  final FixedDecimal inventoryValue;
  final FixedDecimal refundableLanded;
  final FixedDecimal retainedLanded;
  final FixedDecimal supplierCredit;
}

class PurchaseReturnSettlement {
  const PurchaseReturnSettlement({
    required this.excess,
    required this.total,
    required this.paid,
    required this.due,
  });

  final FixedDecimal excess;
  final FixedDecimal total;
  final FixedDecimal paid;
  final FixedDecimal due;
}
