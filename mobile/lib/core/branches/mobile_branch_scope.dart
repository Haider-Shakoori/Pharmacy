import 'package:businessos_pharmacy/core/branches/branch_stream_policy.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

/// An authenticated online scope preview, NOT an offline authorization grant.
class MobileBranchScope {
  MobileBranchScope._({
    required this.tenantId,
    required this.userId,
    required this.activationId,
    required this.mode,
    required this.revision,
    required this.permissions,
    required this.branches,
    required this.locations,
  });

  factory MobileBranchScope.fromJson(
    Map<String, dynamic> json,
    MobileRegistration registration,
  ) {
    Never invalid() => throw const FormatException('Invalid branch scope.');
    String field(Object? value) {
      if (value is! String || value.trim().isEmpty) invalid();
      return value;
    }

    Set<String> ids(Object? value) {
      if (value is! List) invalid();
      final list = value.map(field).toList();
      if (list.toSet().length != list.length) invalid();
      return Set.unmodifiable(list);
    }

    List<Map<String, dynamic>> rows(Object? value) {
      if (value is! List || value.any((row) => row is! Map<String, dynamic>)) {
        invalid();
      }
      return value.cast<Map<String, dynamic>>();
    }

    final mode = field(json['mode']);
    final revision = field(json['revision']);
    if (registration.standalone ||
        json['schema_version'] != 1 ||
        json['tenant_id'] != registration.tenantId ||
        json['user_id'] != registration.userId ||
        !{'all', 'assigned'}.contains(mode) ||
        !RegExp(r'^[a-f0-9]{64}$').hasMatch(revision) ||
        json['enforcement'] != 'preview_only' ||
        json['offline_authorized'] != false) {
      invalid();
    }

    final branchIds = ids(json['branch_ids']);
    final locationIds = ids(json['location_ids']);
    final branches = <String, String>{};
    for (final row in rows(json['branches'])) {
      final id = field(row['id']);
      if (!branchIds.contains(id) || branches.containsKey(id)) invalid();
      branches[id] = field(row['name']);
    }
    final locations = <String, BranchStockLocation>{};
    for (final row in rows(json['locations'])) {
      final id = field(row['id']);
      final branchId = field(row['branch_id']);
      if (!locationIds.contains(id) ||
          locations.containsKey(id) ||
          !branches.containsKey(branchId)) {
        invalid();
      }
      locations[id] = BranchStockLocation(
        id: id,
        branchId: branchId,
        name: field(row['name']),
      );
    }
    if (branches.length != branchIds.length ||
        locations.length != locationIds.length) {
      invalid();
    }

    return MobileBranchScope._(
      tenantId: registration.tenantId,
      userId: registration.userId,
      activationId: registration.activationId,
      mode: mode,
      revision: revision,
      permissions: ids(json['permissions']),
      branches: Map.unmodifiable(branches),
      locations: Map.unmodifiable(locations),
    );
  }

  final String tenantId, userId, activationId, mode, revision;
  final Set<String> permissions;
  final Map<String, String> branches;
  final Map<String, BranchStockLocation> locations;

  String? get defaultBranchId =>
      branches.length == 1 ? branches.keys.single : null;

  bool matches(MobileRegistration registration) =>
      !registration.standalone &&
      tenantId == registration.tenantId &&
      userId == registration.userId &&
      activationId == registration.activationId;

  Set<String> locationsFor(String branchId) {
    if (!branches.containsKey(branchId)) {
      throw const MobileSyncException('Branch is outside current access.');
    }
    return Set.unmodifiable(
      locations.values.where((l) => l.branchId == branchId).map((l) => l.id),
    );
  }

  bool hasCurrentPermissions(MobileRegistration registration) =>
      permissions.length == registration.permissions.toSet().length &&
      permissions.containsAll(registration.permissions);

  void assertPage(String stream, List<Map<String, dynamic>> rows) {
    if (!BranchStreamPolicy.allowed(stream, permissions)) {
      throw const MobileSyncException('Branch stream permission denied.');
    }
    for (final row in rows) {
      final id = row['id'];
      if (id is! String || id.trim().isEmpty) {
        throw const MobileSyncException('Invalid branch record identity.');
      }
      final location = locations[row['stock_location_id']];
      final allowed = switch (stream) {
        'branches' => branches.containsKey(id),
        'stock_locations' =>
          locations[id]?.branchId == row['branch_id'] &&
              locations.containsKey(id),
        'inventory' =>
          location != null && location.branchId == row['branch_id'],
        'medicines' => permissions.any(
          {
            'pos.sell',
            'medicines.manage',
            'inventory.manage',
            'purchases.manage',
          }.contains,
        ),
        // Match the server read policy: a transfer is visible to either
        // endpoint. Posting and transition authorization remain separate.
        'branch_transfers' =>
          locations.containsKey(row['source_location_id']) ||
              locations.containsKey(row['destination_location_id']),
        _ =>
          BranchStreamPolicy.shared.contains(stream) ||
              BranchStreamPolicy.located.contains(stream) && location != null,
      };
      if (!allowed) {
        throw const MobileSyncException(
          'Server returned a record outside branch scope.',
        );
      }
    }
  }
}

class BranchStockLocation {
  const BranchStockLocation({
    required this.id,
    required this.branchId,
    required this.name,
  });
  final String id, branchId, name;
}
