class MobileRegistration {
  const MobileRegistration({
    required this.tenantId,
    required this.tenantName,
    required this.activationId,
    required this.accessToken,
    required this.accessExpiresAt,
    required this.leaseToken,
    required this.leaseExpiresAt,
    required this.userId,
    required this.userName,
    required this.userEmail,
    required this.permissions,
    this.lowStockThreshold = 10,
    this.nearExpiryDays = 90,
    this.deviceId,
    this.leasePublicKey,
    this.cloudBaseUrl,
    this.releasedProtocol = false,
    this.offlineSessionToken,
    this.branchAuthority,
    this.lanAccessToken,
    this.standalone = false,
    this.subscriptionExpiresAt,
    this.subscriptionStatus,
    this.serverBusinessDate,
    this.cashierShiftsEnabled,
    this.supportsInvoicePayments = false,
    this.supportsCatalogRequests = false,
    this.supportsInventoryWriteOff = false,
    this.supportsCreditSales = false,
    this.allowCreditSales = false,
    this.supportsPaymentReversal = false,
    this.supportsNativeShifts = false,
    this.supportsDailyClosing = false,
    this.supportsSupplierCredit = false,
    this.supportsStockTransfers = false,
    this.supportsPurchaseReturn = false,
    this.supportsPurchaseCorrection = false,
    this.supportsNativeCsv = false,
    this.showAvailableMedicines = false,
    this.supportsWalkInAdjustment = false,
    this.allowWalkInAdjustment = false,
  });

  factory MobileRegistration.fromApi(Map<String, dynamic> data) {
    final Map<String, dynamic> tenant = _requiredMap(data['tenant'], 'tenant');
    final Map<String, dynamic> user = _requiredMap(data['user'], 'user');
    final bool released = data['license_protocol'] == 2;
    final Map<String, dynamic> lease = released && data['offline_lease'] == null
        ? <String, dynamic>{}
        : _requiredMap(data['offline_lease'], 'offline_lease');
    final Map<String, dynamic> inventoryPolicy = data['inventory_policy'] is Map
        ? Map<String, dynamic>.from(data['inventory_policy'] as Map)
        : <String, dynamic>{};

    return MobileRegistration(
      tenantId: _requiredString(tenant['id'], 'tenant.id'),
      tenantName: _requiredString(tenant['name'], 'tenant.name'),
      activationId: _requiredString(data['activation_id'], 'activation_id'),
      deviceId: data['device_id']?.toString(),
      accessToken: _requiredString(data['access_token'], 'access_token'),
      accessExpiresAt: DateTime.parse(data['access_expires_at'].toString()),
      leaseToken: released && lease.isEmpty
          ? ''
          : _requiredString(lease['token'], 'offline_lease.token'),
      leaseExpiresAt: released && lease.isEmpty
          ? DateTime.fromMillisecondsSinceEpoch(0, isUtc: true)
          : DateTime.parse(lease['expires_at'].toString()),
      releasedProtocol: released,
      offlineSessionToken: lease['session_token']?.toString(),
      branchAuthority: released
          ? _branchAuthority(data['branch_authority'])
          : null,
      leasePublicKey: lease['public_key']?.toString(),
      userId: _requiredString(user['id'], 'user.id'),
      userName: _requiredString(user['name'], 'user.name'),
      userEmail: _requiredString(user['email'], 'user.email'),
      permissions: _permissions(user['permissions']),
      lowStockThreshold:
          int.tryParse(
            inventoryPolicy['low_stock_threshold']?.toString() ?? '',
          ) ??
          10,
      nearExpiryDays:
          int.tryParse(inventoryPolicy['near_expiry_days']?.toString() ?? '') ??
          90,
      cloudBaseUrl: tenant['cloud_base_url']?.toString(),
      lanAccessToken: data['lan_access_token']?.toString(),
      subscriptionExpiresAt: DateTime.tryParse(
        data['subscription_expires_at']?.toString() ?? '',
      ),
      subscriptionStatus: data['subscription_status']?.toString(),
      serverBusinessDate: data['business_date']?.toString(),
      cashierShiftsEnabled: data['cashier_shifts_enabled'] is bool
          ? data['cashier_shifts_enabled'] as bool
          : null,
      supportsPurchaseReturn: data['native_purchase_return_v1'] == true,
      supportsPurchaseCorrection: data['native_purchase_correction_v1'] == true,
      supportsNativeCsv: data['native_csv_import_v1'] == true,
      showAvailableMedicines: data['show_available_medicines'] == true,
      supportsWalkInAdjustment: data['native_walk_in_adjustment_v1'] == true,
      allowWalkInAdjustment: data['allow_walk_in_total_override'] == true,
      supportsCreditSales:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_credit_sale_v1',
          ),
      allowCreditSales: data['allow_credit_sales'] == true,
      supportsSupplierCredit:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_supplier_credit_v1',
          ),
      supportsDailyClosing:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_daily_closing_v1',
          ),
      supportsStockTransfers:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_stock_transfer_v1',
          ),
      supportsNativeShifts:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_cashier_shift_v1',
          ),
      supportsPaymentReversal:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_payment_reversal_v1',
          ),
      supportsInventoryWriteOff:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'inventory_write_off_v1',
          ),
      supportsCatalogRequests:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'catalog_create_requests_v1',
          ),
      supportsInvoicePayments:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'invoice_payment_requests_v2',
          ),
    );
  }

  factory MobileRegistration.fromJson(Map<String, dynamic> json) {
    return MobileRegistration(
      tenantId: _requiredString(json['tenant_id'], 'tenant_id'),
      tenantName: _requiredString(json['tenant_name'], 'tenant_name'),
      activationId: _requiredString(json['activation_id'], 'activation_id'),
      deviceId: json['device_id']?.toString(),
      accessToken:
          json['standalone'] == true &&
              json['released_protocol'] != true &&
              json['access_token'] == ''
          ? ''
          : _requiredString(json['access_token'], 'access_token'),
      accessExpiresAt: DateTime.parse(json['access_expires_at'].toString()),
      leaseToken: json['released_protocol'] == true && json['lease_token'] == ''
          ? ''
          : _requiredString(json['lease_token'], 'lease_token'),
      releasedProtocol: json['released_protocol'] == true,
      offlineSessionToken: json['offline_session_token']?.toString(),
      branchAuthority: json['released_protocol'] == true
          ? _branchAuthority(json['branch_authority'])
          : null,
      leaseExpiresAt: DateTime.parse(json['lease_expires_at'].toString()),
      leasePublicKey: json['lease_public_key']?.toString(),
      userId: _requiredString(json['user_id'], 'user_id'),
      userName: _requiredString(json['user_name'], 'user_name'),
      userEmail: _requiredString(json['user_email'], 'user_email'),
      permissions: _permissions(json['permissions']),
      lowStockThreshold:
          int.tryParse(json['low_stock_threshold']?.toString() ?? '') ?? 10,
      nearExpiryDays:
          int.tryParse(json['near_expiry_days']?.toString() ?? '') ?? 90,
      cloudBaseUrl: json['cloud_base_url']?.toString(),
      lanAccessToken: json['lan_access_token']?.toString(),
      standalone: json['standalone'] == true,
      subscriptionExpiresAt: DateTime.tryParse(
        json['subscription_expires_at']?.toString() ?? '',
      ),
      subscriptionStatus: json['subscription_status']?.toString(),
      serverBusinessDate: json['server_business_date']?.toString(),
      cashierShiftsEnabled: json['cashier_shifts_enabled'] is bool
          ? json['cashier_shifts_enabled'] as bool
          : null,
      supportsPurchaseReturn: json['native_purchase_return_v1'] == true,
      supportsPurchaseCorrection: json['native_purchase_correction_v1'] == true,
      supportsNativeCsv: json['native_csv_import_v1'] == true,
      showAvailableMedicines: json['show_available_medicines'] == true,
      supportsWalkInAdjustment: json['native_walk_in_adjustment_v1'] == true,
      allowWalkInAdjustment: json['allow_walk_in_total_override'] == true,
      supportsInvoicePayments: json['supports_invoice_payments'] == true,
      supportsCatalogRequests: json['supports_catalog_requests'] == true,
      supportsInventoryWriteOff: json['supports_inventory_write_off'] == true,
      supportsCreditSales: json['supports_credit_sales'] == true,
      allowCreditSales: json['allow_credit_sales'] == true,
      supportsPaymentReversal: json['supports_payment_reversal'] == true,
      supportsNativeShifts: json['supports_native_shifts'] == true,
      supportsDailyClosing: json['supports_daily_closing'] == true,
      supportsSupplierCredit: json['supports_supplier_credit'] == true,
      supportsStockTransfers: json['supports_stock_transfers'] == true,
    );
  }

  static Map<String, dynamic>? _branchAuthority(Object? value) {
    if (value == null) return null;
    final bundle = _requiredMap(value, 'branch_authority');
    final token = bundle['token'];
    if (token is! String || token.isEmpty || token.length > 8192) {
      throw const FormatException('Invalid branch authority response.');
    }
    return Map.unmodifiable({
      'token': token,
      'scope': _requiredMap(bundle['scope'], 'branch_authority.scope'),
    });
  }

  static Map<String, dynamic> _requiredMap(Object? value, String field) {
    if (value is! Map) {
      throw FormatException('Invalid mobile registration field: $field');
    }
    try {
      return Map<String, dynamic>.from(value);
    } on TypeError {
      throw FormatException('Invalid mobile registration field: $field');
    }
  }

  static List<String> _permissions(Object? value) {
    if (value == null) return const <String>[];
    if (value is! List || value.any((item) => item is! String)) {
      throw const FormatException('Invalid mobile registration permissions.');
    }
    return List<String>.unmodifiable(value.cast<String>());
  }

  static String _requiredString(Object? value, String field) {
    if (value is! String && value is! num) {
      throw FormatException('Invalid mobile registration field: $field');
    }
    final text = value.toString().trim();
    if (text.isEmpty || text == 'null') {
      throw FormatException('Missing mobile registration field: $field');
    }
    return text;
  }

  MobileRegistration withRefreshedSession(Map<String, dynamic> data) {
    if (releasedProtocol) {
      final next = MobileRegistration.fromApi(data);
      if (!next.releasedProtocol ||
          next.tenantId != tenantId ||
          next.activationId != activationId ||
          next.userId != userId ||
          next.deviceId != deviceId) {
        throw const FormatException(
          'Released mobile session identity changed.',
        );
      }
      return next;
    }
    if (data['license_protocol'] == 2) {
      throw const FormatException(
        'Explicit released mobile enrollment is required.',
      );
    }
    final Map<String, dynamic> lease = _requiredMap(
      data['offline_lease'],
      'offline_lease',
    );
    final Map<String, dynamic>? user = data['user'] == null
        ? null
        : _requiredMap(data['user'], 'user');
    final Map<String, dynamic> inventoryPolicy = data['inventory_policy'] is Map
        ? Map<String, dynamic>.from(data['inventory_policy'] as Map)
        : <String, dynamic>{};

    final Map<String, dynamic>? tenant = data['tenant'] == null
        ? null
        : _requiredMap(data['tenant'], 'tenant');

    // A refresh must never silently change the identity that owns local data.
    if (tenant != null &&
        _requiredString(tenant['id'], 'tenant.id') != tenantId) {
      throw const FormatException(
        'Session refresh returned a different tenant.',
      );
    }
    if (data['tenant_id'] != null &&
        _requiredString(data['tenant_id'], 'tenant_id') != tenantId) {
      throw const FormatException(
        'Session refresh returned a different tenant.',
      );
    }
    if (user != null && _requiredString(user['id'], 'user.id') != userId) {
      throw const FormatException('Session refresh returned a different user.');
    }
    if (data['activation_id'] != null &&
        _requiredString(data['activation_id'], 'activation_id') !=
            activationId) {
      throw const FormatException(
        'Session refresh returned a different activation.',
      );
    }
    if (deviceId != null &&
        data['device_id'] != null &&
        _requiredString(data['device_id'], 'device_id') != deviceId) {
      throw const FormatException(
        'Session refresh returned a different device.',
      );
    }

    return MobileRegistration(
      tenantId: tenantId,
      tenantName: tenantName,
      activationId: activationId,
      deviceId: data['device_id'] == null
          ? deviceId
          : _requiredString(data['device_id'], 'device_id'),
      accessToken: _requiredString(data['access_token'], 'access_token'),
      accessExpiresAt: DateTime.parse(data['access_expires_at'].toString()),
      leaseToken: _requiredString(lease['token'], 'offline_lease.token'),
      leaseExpiresAt: DateTime.parse(lease['expires_at'].toString()),
      leasePublicKey: lease['public_key']?.toString() ?? leasePublicKey,
      userId: user == null ? userId : _requiredString(user['id'], 'user.id'),
      userName: user == null
          ? userName
          : _requiredString(user['name'], 'user.name'),
      userEmail: user == null
          ? userEmail
          : _requiredString(user['email'], 'user.email'),
      permissions: user == null
          ? permissions
          : _permissions(user['permissions']),
      lowStockThreshold:
          int.tryParse(
            inventoryPolicy['low_stock_threshold']?.toString() ?? '',
          ) ??
          lowStockThreshold,
      nearExpiryDays:
          int.tryParse(inventoryPolicy['near_expiry_days']?.toString() ?? '') ??
          nearExpiryDays,
      cloudBaseUrl: cloudBaseUrl,
      lanAccessToken: data['lan_access_token']?.toString(),
      subscriptionExpiresAt: data.containsKey('subscription_expires_at')
          ? DateTime.tryParse(data['subscription_expires_at']?.toString() ?? '')
          : subscriptionExpiresAt,
      subscriptionStatus:
          data['subscription_status']?.toString() ?? subscriptionStatus,
      serverBusinessDate: data['business_date']?.toString(),
      cashierShiftsEnabled: data['cashier_shifts_enabled'] is bool
          ? data['cashier_shifts_enabled'] as bool
          : null,
      supportsPurchaseReturn: data['native_purchase_return_v1'] == true,
      supportsPurchaseCorrection: data['native_purchase_correction_v1'] == true,
      supportsNativeCsv: data['native_csv_import_v1'] == true,
      showAvailableMedicines: data['show_available_medicines'] == true,
      supportsWalkInAdjustment: data['native_walk_in_adjustment_v1'] == true,
      allowWalkInAdjustment: data['allow_walk_in_total_override'] == true,
      supportsCreditSales:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_credit_sale_v1',
          ),
      allowCreditSales: data['allow_credit_sales'] == true,
      supportsSupplierCredit:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_supplier_credit_v1',
          ),
      supportsDailyClosing:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_daily_closing_v1',
          ),
      supportsStockTransfers:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_stock_transfer_v1',
          ),
      supportsNativeShifts:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_cashier_shift_v1',
          ),
      supportsPaymentReversal:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'mobile_payment_reversal_v1',
          ),
      supportsInventoryWriteOff:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'inventory_write_off_v1',
          ),
      supportsCatalogRequests:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'catalog_create_requests_v1',
          ),
      supportsInvoicePayments:
          data['mobile_capabilities'] is List &&
          (data['mobile_capabilities'] as List).contains(
            'invoice_payment_requests_v2',
          ),
    );
  }

  final String tenantId;
  final String tenantName;
  final String activationId;
  final String? deviceId;
  final String accessToken;
  final DateTime accessExpiresAt;
  final String leaseToken;
  final DateTime leaseExpiresAt;
  final String? leasePublicKey;
  final String userId;
  final String userName;
  final String userEmail;
  final List<String> permissions;
  final int lowStockThreshold;
  final int nearExpiryDays;
  final String? cloudBaseUrl;
  final String? lanAccessToken;
  final bool standalone;
  final DateTime? subscriptionExpiresAt;
  final String? subscriptionStatus, serverBusinessDate;
  final bool? cashierShiftsEnabled;
  final bool supportsPurchaseReturn,
      supportsPurchaseCorrection,
      supportsNativeCsv;
  final bool showAvailableMedicines;
  final bool supportsWalkInAdjustment, allowWalkInAdjustment;

  // Hosted posting must remain disabled until server parity is reconciled.
  bool get canSyncWalkInAdjustment => false;

  // Only the signed branch workspace may use this capability. The workspace
  // must also revalidate its grant and the current registration at checkout.
  bool get canStageBranchWalkInAdjustment =>
      releasedProtocol &&
      !standalone &&
      branchAuthority != null &&
      supportsWalkInAdjustment &&
      allowWalkInAdjustment &&
      !accessExpired &&
      !leaseExpired &&
      permissions.contains('pos.sell') &&
      permissions.contains('pos.price_override');
  final bool supportsInvoicePayments,
      supportsCatalogRequests,
      supportsInventoryWriteOff;
  final bool supportsCreditSales, allowCreditSales, supportsPaymentReversal;
  final bool supportsNativeShifts,
      supportsStockTransfers,
      supportsDailyClosing,
      supportsSupplierCredit;
  final bool releasedProtocol;
  final String? offlineSessionToken;
  final Map<String, dynamic>? branchAuthority;

  bool get accessExpired => !DateTime.now().isBefore(accessExpiresAt);

  bool get leaseExpired => !DateTime.now().isBefore(leaseExpiresAt);

  Map<String, Object?> toJson() {
    return <String, Object?>{
      'tenant_id': tenantId,
      'tenant_name': tenantName,
      'activation_id': activationId,
      'device_id': deviceId,
      'access_token': accessToken,
      'access_expires_at': accessExpiresAt.toUtc().toIso8601String(),
      'lease_token': leaseToken,
      'lease_expires_at': leaseExpiresAt.toUtc().toIso8601String(),
      'lease_public_key': leasePublicKey,
      'user_id': userId,
      'user_name': userName,
      'user_email': userEmail,
      'permissions': permissions,
      'low_stock_threshold': lowStockThreshold,
      'near_expiry_days': nearExpiryDays,
      'cloud_base_url': cloudBaseUrl,
      'released_protocol': releasedProtocol,
      'offline_session_token': offlineSessionToken,
      if (releasedProtocol && branchAuthority != null)
        'branch_authority': branchAuthority,
      'lan_access_token': lanAccessToken,
      'standalone': standalone,
      'subscription_expires_at': subscriptionExpiresAt
          ?.toUtc()
          .toIso8601String(),
      'subscription_status': subscriptionStatus,
      'server_business_date': serverBusinessDate,
      'cashier_shifts_enabled': cashierShiftsEnabled,
      'native_purchase_return_v1': supportsPurchaseReturn,
      'native_purchase_correction_v1': supportsPurchaseCorrection,
      'native_csv_import_v1': supportsNativeCsv,
      'show_available_medicines': showAvailableMedicines,
      'native_walk_in_adjustment_v1': supportsWalkInAdjustment,
      'allow_walk_in_total_override': allowWalkInAdjustment,
      'supports_invoice_payments': supportsInvoicePayments,
      'supports_catalog_requests': supportsCatalogRequests,
      'supports_inventory_write_off': supportsInventoryWriteOff,
      'supports_credit_sales': supportsCreditSales,
      'allow_credit_sales': allowCreditSales,
      'supports_payment_reversal': supportsPaymentReversal,
      'supports_native_shifts': supportsNativeShifts,
      'supports_daily_closing': supportsDailyClosing,
      'supports_supplier_credit': supportsSupplierCredit,
      'supports_stock_transfers': supportsStockTransfers,
    };
  }
}
