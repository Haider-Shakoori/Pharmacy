<?php

return [
    'title' => 'Import medicines',
    'help' => 'Only brand_name is required. Other columns are optional. Existing medicines are never overwritten. UTF-8 CSV, up to 5,000 rows.',
    'download' => 'Download CSV template',
    'upload' => 'Import CSV',
    'invalid_file' => 'Unable to read the CSV file.',
    'invalid_header' => 'Invalid CSV header. Use the downloaded template.',
    'row_limit' => 'The CSV may contain at most 5,000 data rows.',
    'invalid_row' => 'Invalid column count or UTF-8 encoding.',
    'row_error' => 'Row :row: :message',
    'empty_file' => 'The CSV contains no medicines.',
    'conflict' => 'Medicine code or barcode conflicts with an existing medicine.',
    'success' => 'Imported :created medicines; skipped :skipped existing medicines.',
];
