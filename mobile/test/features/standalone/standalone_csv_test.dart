import 'package:businessos_pharmacy/features/standalone/data/standalone_csv.dart';
import 'package:flutter_test/flutter_test.dart';

void main() {
  test('short UTF-8 CSV accepts BOM, quotes and multilingual values', () {
    final csv =
        '\uFEFFmedicine_code,brand_name,generic_name\r\n'
        'M1,"دوای نمونه, 500","a ""quoted"" value"\r\n';
    final rows = StandaloneCsv.decode(csv, ['medicine_code', 'brand_name']);
    expect(rows.single['medicine_code'], 'M1');
    expect(rows.single['brand_name'], 'دوای نمونه, 500');
    expect(rows.single['generic_name'], 'a "quoted" value');
  });

  test('inventory template preserves identity and blank input fields', () {
    final csv = StandaloneCsv.encode([
      StandaloneCsv.inventoryColumns,
      ['id-1', 'M1', 'Medicine', '', '', '', '', ''],
    ]);
    final row = StandaloneCsv.decode(csv, ['medicine_id', 'quantity']).single;
    expect(row['medicine_id'], 'id-1');
    expect(row['quantity'], isEmpty);
    expect(StandaloneCsv.cell('=1+1'), '"\'=1+1"');
  });

  test('rejects duplicate headers, malformed quoting and row widths', () {
    for (final csv in [
      'medicine_code,medicine_code\nM1,M2',
      'medicine_code,brand_name\nM1,"broken',
      'medicine_code,brand_name\nM1',
    ]) {
      expect(
        () => StandaloneCsv.decode(csv, ['medicine_code', 'brand_name']),
        throwsFormatException,
      );
    }
  });
}
