import 'dart:convert';

/// Bounded, strict CSV reader. Supports UTF-8 BOM, CRLF, quoted commas and
/// escaped quotes, including multiline quoted cells.
class StandaloneCsv {
  static const medicineColumns = [
    'medicine_code',
    'brand_name',
    'generic_name',
    'strength',
    'barcode',
    'sale_unit',
  ];
  static const inventoryColumns = [
    'medicine_id',
    'medicine_code',
    'brand_name',
    'batch_number',
    'expiry_date',
    'quantity',
    'purchase_cost',
    'sale_price',
  ];
  static String encode(Iterable<Iterable<String>> rows) =>
      '\uFEFF${rows.map((row) => row.map(cell).join(',')).join('\r\n')}\r\n';

  static String cell(String value) {
    final safe = value.isNotEmpty && RegExp(r'^[=+@\-\t\r]').hasMatch(value)
        ? "'$value"
        : value;
    return '"${safe.replaceAll('"', '""')}"';
  }

  static List<Map<String, String>> decode(String input, List<String> required) {
    if (utf8.encode(input).length > 5 * 1024 * 1024) {
      throw const FormatException('CSV exceeds 5 MB.');
    }
    final text = input.startsWith('\uFEFF') ? input.substring(1) : input;
    final records = <List<String>>[];
    var row = <String>[];
    var field = StringBuffer();
    var quoted = false, closed = false, started = false;
    void finishField() {
      row.add(field.toString().trim());
      field = StringBuffer();
      closed = false;
      started = false;
    }

    void finishRow() {
      finishField();
      if (row.any((value) => value.isNotEmpty)) records.add(row);
      row = <String>[];
      if (records.length > 10001) {
        throw const FormatException('CSV exceeds 10,000 rows.');
      }
    }

    for (var i = 0; i < text.length; i++) {
      final c = text[i];
      if (quoted) {
        if (c == '"') {
          if (i + 1 < text.length && text[i + 1] == '"') {
            field.write('"');
            i++;
          } else {
            quoted = false;
            closed = true;
          }
        } else {
          field.write(c);
        }
        continue;
      }
      if (c == ',') {
        finishField();
      } else if (c == '\n' || c == '\r') {
        if (c == '\r' && i + 1 < text.length && text[i + 1] == '\n') i++;
        finishRow();
      } else if (c == '"' && !started && !closed) {
        quoted = true;
        started = true;
      } else {
        if (closed || c == '"') {
          throw const FormatException('Invalid CSV quoting.');
        }
        field.write(c);
        started = true;
      }
    }
    if (quoted) throw const FormatException('Unclosed quoted CSV cell.');
    if (row.isNotEmpty || field.isNotEmpty || closed) finishRow();
    if (records.isEmpty) throw const FormatException('CSV is empty.');
    final header = records.removeAt(0).map((x) => x.toLowerCase()).toList();
    if (header.toSet().length != header.length ||
        !required.every(header.contains)) {
      throw const FormatException('Missing or duplicate CSV columns.');
    }
    return [
      for (var i = 0; i < records.length; i++)
        if (records[i].length == header.length)
          {for (var j = 0; j < header.length; j++) header[j]: records[i][j]}
        else
          throw FormatException('CSV row ${i + 2}: column count differs.'),
    ];
  }
}
