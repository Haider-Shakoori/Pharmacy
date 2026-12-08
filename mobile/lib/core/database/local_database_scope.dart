import 'dart:convert';

import 'package:cryptography/cryptography.dart';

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

  /// Separate namespace; never reuse or rename a tenant-wide legacy database.
  /// Call only after validating current branch authority.
  static Future<LocalDatabaseScope> forBranch({
    required String tenantId,
    required String userId,
    required String activationId,
    required String deviceId,
    required String branchId,
    required String revision,
  }) async {
    final identity = [tenantId, userId, activationId, deviceId, branchId];
    if (identity.any(
          (id) =>
              id.isEmpty ||
              id.length > 200 ||
              id.trim() != id ||
              id.contains(RegExp(r'[\x00-\x1f\x7f]')),
        ) ||
        !RegExp(r'^[a-f0-9]{64}$').hasMatch(revision)) {
      throw const FormatException('Invalid branch database identity.');
    }
    final digest = await Sha256().hash(
      utf8.encode(jsonEncode(['branch-db-v1', ...identity, revision])),
    );
    final key = digest.bytes
        .map((b) => b.toRadixString(16).padLeft(2, '0'))
        .join();
    return LocalDatabaseScope._('branch~$key');
  }

  /// Reconciliation only: caller must first obtain the name from its
  /// protected pending-workspace journal and validate the stored origin.
  factory LocalDatabaseScope.retainedBranchNamespace(String name) {
    const prefix = 'businessos_pharmacy_';
    if (!RegExp(r'^businessos_pharmacy_branch~[a-f0-9]{64}$').hasMatch(name)) {
      throw const FormatException('Invalid retained branch namespace.');
    }
    return LocalDatabaseScope._(name.substring(prefix.length));
  }

  static const LocalDatabaseScope unbound = LocalDatabaseScope._('unbound');

  final String storageKey;
  final bool standalone;

  String get databaseName => standalone
      ? 'businessos_pharmacy_standalone~$storageKey'
      : 'businessos_pharmacy_$storageKey';
}
