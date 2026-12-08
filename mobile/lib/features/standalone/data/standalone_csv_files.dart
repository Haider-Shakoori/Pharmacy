import 'dart:convert';
import 'dart:typed_data';

import 'package:file_picker/file_picker.dart';

/// User-selected local documents only. No CSV bytes are sent to a server.
class StandaloneCsvFiles {
  static const maxBytes = 5 * 1024 * 1024;

  static Future<String?> pick() async {
    final file = await FilePicker.pickFile(
      type: FileType.custom,
      allowedExtensions: ['csv'],
    );
    if (file == null) return null;
    if (file.size > maxBytes || !file.name.toLowerCase().endsWith('.csv')) {
      throw const FormatException('Choose a CSV file no larger than 5 MB.');
    }
    final bytes = await file.readAsBytes();
    if (bytes.length > maxBytes) {
      throw const FormatException('CSV exceeds 5 MB.');
    }
    return utf8.decode(bytes);
  }

  static Future<bool> save(String name, String content) async {
    final bytes = Uint8List.fromList(utf8.encode(content));
    if (bytes.length > maxBytes) {
      throw const FormatException('CSV exceeds 5 MB.');
    }
    final result = await FilePicker.saveFile(
      fileName: name,
      bytes: bytes,
      mimeType: 'text/csv',
      type: FileType.custom,
      allowedExtensions: ['csv'],
    );
    return result != null;
  }
}
