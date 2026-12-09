class BranchCommandPolicy {
  static const permissions = <String, Set<String>>{
    'mobile.branch.closing.transition': {'daily_closing.approve'},
    'mobile.branch.payment.reverse': {'accounting.manage'},
    'sale.completed': {'pos.sell'},
    'mobile.branch.purchase.create': {'purchases.manage'},
    'mobile.branch.purchase.transition': {'purchases.manage'},
    'mobile.branch.purchase.invoice': {'purchases.manage'},
    'mobile.branch.receipt.capture': {'purchases.manage'},
    'mobile.branch.receipt.post': {'inventory.manage'},
    'mobile.branch.inventory.adjust': {'inventory.adjust'},
    'mobile.branch.sale.return': {'returns.manage'},
    'mobile.customer.payment': {'customers.manage', 'pos.sell'},
    'mobile.supplier.payment': {'purchases.manage', 'purchases.pay'},
    'purchase.return.v1': {
      'inventory.adjust',
      'purchases.manage',
      'accounting.manage',
    },
    'purchase.correction.complete.v1': {
      'inventory.adjust',
      'inventory.manage',
      'purchases.manage',
      'purchases.approve',
      'accounting.manage',
    },
    'purchase.correction.v1': {
      'inventory.adjust',
      'purchases.manage',
      'accounting.manage',
    },
    'mobile.supplier.credit_note': {
      'inventory.adjust',
      'purchases.manage',
      'accounting.manage',
    },
    'mobile.inventory.write_off': {'inventory.adjust'},
    'mobile.cashier.shift': {'daily_closing.perform'},
  };

  static bool allowed(
    String type,
    Map<String, dynamic> payload,
    Set<String> granted,
  ) {
    if (type == 'native.csv.import.v1') {
      return switch (payload['kind']) {
        'medicines' => granted.contains('medicines.manage'),
        'inventory' => granted.containsAll({
          'inventory.manage',
          'inventory.adjust',
          'accounting.manage',
        }),
        _ => false,
      };
    }
    final required = permissions[type];
    if (required == null) return false;
    if (type == 'mobile.branch.purchase.transition' &&
        payload['operation'] == 'approve') {
      return granted.contains('purchases.approve');
    }
    if (type == 'purchase.return.v1' &&
        payload['confirmed_refund'] != '0.0000' &&
        !granted.contains('purchases.pay')) {
      return false;
    }
    return granted.containsAll(required);
  }
}
