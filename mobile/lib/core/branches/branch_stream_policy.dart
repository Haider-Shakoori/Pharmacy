/// Shared tenant directories are permitted; transactional rows always carry
/// their server-derived stock location, including receipt-bound invoices.
class BranchStreamPolicy {
  static const permissions = <String, Set<String>>{
    'branches': {},
    'stock_locations': {},
    'medicines': {
      'pos.sell',
      'medicines.manage',
      'inventory.manage',
      'purchases.manage',
    },
    'inventory': {
      'pos.sell',
      'medicines.manage',
      'inventory.manage',
      'purchases.manage',
    },
    'customers': {'pos.sell', 'customers.manage'},
    'suppliers': {'purchases.manage', 'purchases.pay'},
    'sales': {
      'pos.sell',
      'returns.manage',
      'reports.view',
      'accounting.manage',
    },
    'goods_receipts': {
      'purchases.manage',
      'purchases.pay',
      'inventory.manage',
      'accounting.manage',
      'reports.view',
    },
    'purchase_orders': {
      'purchases.manage',
      'purchases.pay',
      'accounting.manage',
      'reports.view',
    },
    'purchase_invoices': {
      'purchases.manage',
      'purchases.pay',
      'accounting.manage',
      'reports.view',
    },
    'supplier_payments': {
      'purchases.manage',
      'purchases.pay',
      'accounting.manage',
      'reports.view',
    },
    'customer_settlements': {
      'customers.manage',
      'pos.sell',
      'accounting.manage',
      'reports.view',
    },
    'stock_movements': {'inventory.manage', 'inventory.adjust', 'reports.view'},
    'inventory_adjustments': {
      'inventory.manage',
      'inventory.adjust',
      'reports.view',
    },
    'cashier_shifts': {
      'daily_closing.perform',
      'daily_closing.approve',
      'accounting.manage',
      'reports.view',
    },
    'daily_closings': {
      'daily_closing.perform',
      'daily_closing.approve',
      'accounting.manage',
      'reports.view',
    },
    'expenses': {'accounting.manage', 'reports.view'},
    'branch_transfers': {
      'transfers.request',
      'transfers.approve',
      'transfers.dispatch',
      'transfers.receive',
    },
  };
  static const shared = {'medicines', 'customers', 'suppliers'};
  static const located = {
    'goods_receipts',
    'sales',
    'purchase_orders',
    'purchase_invoices',
    'supplier_payments',
    'customer_settlements',
    'stock_movements',
    'inventory_adjustments',
    'cashier_shifts',
    'daily_closings',
    'expenses',
  };
  static bool allowed(String stream, Set<String> granted) {
    final needed = permissions[stream];
    return needed != null && (needed.isEmpty || needed.any(granted.contains));
  }
}
