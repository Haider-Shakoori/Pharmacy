class LocalDatabaseScope {
  const LocalDatabaseScope._(this.storageKey, {this.standalone = false});

  factory LocalDatabaseScope.forTenant(String tenantId) {
    final String normalized = tenantId
        .trim()
        .toLowerCase()
        .replaceAll(RegExp(r'[^a-z0-9_-]+'), '_')
        .replaceAll(RegExp(r'_+'), '_')
        .replaceAll(RegExp(r'^_+|_+$'), '');

    if (normalized.isEmpty || !RegExp(r'[a-z0-9]').hasMatch(normalized)) {
      throw const FormatException(
        'Tenant database scope must contain an alphanumeric character.',
      );
    }

    return LocalDatabaseScope._(normalized);
  }

  factory LocalDatabaseScope.forStandalone(
    String tenantId,
    String deviceId,
    String userId,
  ) {
    final key = [
      tenantId,
      deviceId,
      userId,
    ].map((s) => Uri.encodeComponent(s)).join('~');
    if (key.length > 200 ||
        [
          tenantId,
          deviceId,
          userId,
        ].any((s) => !RegExp(r'^[A-Za-z0-9_-]+$').hasMatch(s))) {
      throw const FormatException('Invalid standalone identity.');
    }
    return LocalDatabaseScope._(key, standalone: true);
  }

  static const LocalDatabaseScope unbound = LocalDatabaseScope._('unbound');

  final String storageKey;
  final bool standalone;

  String get databaseName => standalone
      ? 'businessos_pharmacy_standalone~$storageKey'
      : 'businessos_pharmacy_$storageKey';
}
