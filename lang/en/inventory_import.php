<?php

return [
    'title' => 'Import inventory stock',
    'help' => 'Download all active medicines for the selected location. Fill quantity, purchase cost and sale price; add expiry when required and batch number if available. Leave unused rows blank. Repeat a medicine on separate rows for different batches. Keep medicine_id and import_token unchanged.',
    'confirm' => 'I confirm this adds stock to the selected location, not replaces existing stock.',
    'row_limit' => 'The CSV may contain at most 20,000 data rows.',
    'invalid_token' => 'Use a template downloaded for this pharmacy and location; do not change its import token.',
    'duplicate_row' => 'Duplicate medicine/batch/expiry row in this template.',
    'empty_stock' => 'No stock quantities were entered.',
    'closed_day' => 'The business day is closed.',
    'unknown_medicine' => 'Medicine is missing or inactive.',
    'expiry_required' => 'An expiry date is required for this medicine.',
    'changed_row' => 'This row has already been imported with different values. Use an authorized stock adjustment.',
    'success' => 'Imported :created stock batches; skipped :skipped previously imported rows.',
    'stock_cost' => 'Stock cost (authorized locations)',
    'stock_quantity' => 'Stock quantity (authorized locations)',
    'export_filtered' => 'Export filtered inventory',
    'export_expired' => 'Export expired stock',
    'export_low_stock' => 'Export low stock',
    'page_size' => 'Rows per page',
];
