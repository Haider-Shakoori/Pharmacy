import 'package:businessos_pharmacy/core/decimal/fixed_decimal.dart';
import 'package:businessos_pharmacy/features/pos/domain/walk_in_total_allocator.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  List<String> allocate(List<String> weights, String extra) =>
      WalkInTotalAllocator.distribute(
        weights.map(FixedDecimal.parse).toList(),
        FixedDecimal.parse(extra),
      ).map((value) => value.toString()).toList();

  test('allocates 20 AFN across a 480 AFN invoice', () {
    expect(allocate(['200', '280'], '20'), ['8.3333', '11.6667']);
  });

  test('rounding matches Laravel and preserves exact total', () {
    expect(allocate(['1', '1', '1'], '0.0001'), [
      '0.0000',
      '0.0001',
      '0.0000',
    ]);
    expect(allocate(['1', '1'], '0.0001'), ['0.0001', '0.0000']);
    expect(allocate(['0', '10', '0'], '2'), [
      '0.0000',
      '2.0000',
      '0.0000',
    ]);
    expect(allocate(['0', '0'], '0'), ['0.0000', '0.0000']);
  });

  test('rejects negative amounts and positive extra without a base', () {
    expect(() => allocate(['-1'], '0'), throwsFormatException);
    expect(() => allocate(['1'], '-1'), throwsFormatException);
    expect(() => allocate(['1'], '0.00001'), throwsFormatException);
    expect(() => allocate(['0'], '1'), throwsFormatException);
  });

  test('large amounts retain exact four-decimal arithmetic', () {
    expect(allocate(['999999999999', '999999999999'], '999999999999'), [
      '499999999999.5000',
      '499999999999.5000',
    ]);
  });
}
