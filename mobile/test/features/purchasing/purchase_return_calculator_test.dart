import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/purchasing/domain/purchase_return_calculator.dart';
import 'package:flutter_test/flutter_test.dart';

FixedDecimal d(String value) => FixedDecimal.parse(value);

void main() {
  test('repeated partial returns conserve all components', () {
    final parts = [
      for (var i = 0; i < 3; i++)
        PurchaseReturnCalculator.calculate(
          received: d('2'),
          bonus: d('1'),
          ordered: d('2'),
          unitCost: d('10'),
          discount: d('1'),
          landed: d('2'),
          alreadyReturned: d('$i'),
          quantity: d('1'),
          refundableLanded: true,
        ),
    ];
    expect(
      parts.fold(FixedDecimal.zero, (sum, part) => sum + part.subtotal),
      d('20'),
    );
    expect(
      parts.fold(FixedDecimal.zero, (sum, part) => sum + part.discount),
      d('1'),
    );
    expect(
      parts.fold(FixedDecimal.zero, (sum, part) => sum + part.landed),
      d('2'),
    );
    expect(
      parts.fold(FixedDecimal.zero, (sum, part) => sum + part.supplierCredit),
      d('21'),
    );
  });

  test('non-refundable landed cost is separate from supplier credit', () {
    final value = PurchaseReturnCalculator.calculate(
      received: d('8'),
      bonus: d('2'),
      ordered: d('10'),
      unitCost: d('10'),
      discount: d('5'),
      landed: d('10'),
      alreadyReturned: d('0'),
      quantity: d('5'),
      refundableLanded: false,
    );
    expect(value.subtotal, d('40'));
    expect(value.discount, d('2'));
    expect(value.retainedLanded, d('4'));
    expect(value.inventoryValue, d('42'));
    expect(value.supplierCredit, d('38'));
  });

  test('settlement reduces unpaid balance before returning cash', () {
    for (final (paid, excess, netPaid, due) in [
      ('0', '0', '0', '60'),
      ('40', '0', '40', '20'),
      ('80', '20', '60', '0'),
      ('100', '40', '60', '0'),
    ]) {
      final value = PurchaseReturnCalculator.settle(
        total: d('100'),
        paid: d(paid),
        returned: d('40'),
      );
      expect(value.excess, d(excess));
      expect(value.total, d('60'));
      expect(value.paid, d(netPaid));
      expect(value.due, d(due));
    }
  });

  test('rejects over-return and inconsistent paid amount', () {
    expect(
      () => PurchaseReturnCalculator.calculate(
        received: d('2'),
        bonus: d('1'),
        ordered: d('2'),
        unitCost: d('10'),
        discount: d('0'),
        landed: d('0'),
        alreadyReturned: d('2'),
        quantity: d('2'),
        refundableLanded: true,
      ),
      throwsFormatException,
    );
    expect(
      () => PurchaseReturnCalculator.settle(
        total: d('100'),
        paid: d('110'),
        returned: d('10'),
      ),
      throwsFormatException,
    );
  });
}
