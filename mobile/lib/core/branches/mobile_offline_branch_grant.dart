import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_verifier.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:cryptography/cryptography.dart';

/// Staged mobile grant contract. Not accepted as a bearer or a license.
class VerifiedMobileBranchGrant {
  VerifiedMobileBranchGrant._(
    this.scope,
    this.issuedAt,
    this.expiresAt,
    this.deviceId,
  );

  final MobileBranchScope scope;
  final DateTime issuedAt, expiresAt;
  final String deviceId;

  Future<LocalDatabaseScope> databaseScope(String branchId) async {
    if (!scope.branches.containsKey(branchId) ||
        scope.locationsFor(branchId).isEmpty) {
      throw const FormatException('Branch outside verified grant.');
    }
    return LocalDatabaseScope.forBranch(
      tenantId: scope.tenantId,
      userId: scope.userId,
      activationId: scope.activationId,
      deviceId: deviceId,
      branchId: branchId,
      revision: scope.revision,
    );
  }
}

class MobileOfflineBranchGrantVerifier {
  MobileOfflineBranchGrantVerifier({ReleasedMobileProtocol? released})
    : _released = released ?? ReleasedMobileProtocol();

  final ReleasedMobileProtocol _released;

  static const maxLifetime = Duration(minutes: 15);

  /// [lastSeen] must come from a protected monotonic clock anchor, not user input.
  /// A caller must reverify for each protected operation; never persist this result.
  Future<VerifiedMobileBranchGrant> verify({
    required String token,
    required MobileRegistration registration,
    required MobileBranchScope scope,
    required DateTime now,
    required DateTime lastSeen,
  }) async {
    Never invalid() =>
        throw const FormatException('Invalid offline branch grant.');
    try {
      final keyText = registration.leasePublicKey;
      final deviceId = registration.deviceId;
      if (!scope.matches(registration) ||
          !scope.hasCurrentPermissions(registration) ||
          scope.branches.isEmpty ||
          scope.locations.isEmpty ||
          (!registration.releasedProtocol && keyText == null) ||
          deviceId == null ||
          deviceId.isEmpty ||
          token.length > 8192 ||
          registration.accessToken.isEmpty) {
        invalid();
      }
      final Map<String, dynamic> claims;
      if (registration.releasedProtocol) {
        claims = await _released.verifyBranchGrant(registration, token);
      } else {
        final parts = token.split('.');
        if (parts.length != 3 ||
            parts[0] != 'v1' ||
            parts
                .skip(1)
                .any((part) => !RegExp(r'^[A-Za-z0-9_-]+$').hasMatch(part))) {
          invalid();
        }
        final payload = base64Url.decode(base64Url.normalize(parts[1]));
        final signature = base64Url.decode(base64Url.normalize(parts[2]));
        final key = base64Decode(keyText!);
        if (key.length != 32 ||
            signature.length != 64 ||
            !await Ed25519().verify(
              payload,
              signature: Signature(
                signature,
                publicKey: SimplePublicKey(key, type: KeyPairType.ed25519),
              ),
            )) {
          invalid();
        }
        final decoded = jsonDecode(utf8.decode(payload));
        if (decoded is! Map<String, dynamic>) invalid();
        claims = decoded;
      }
      bool exactIds(Object? actual, Iterable<String> expected) =>
          actual is List &&
          actual.every((id) => id is String) &&
          actual.length == expected.length &&
          actual.toSet().length == actual.length &&
          actual.toSet().containsAll(expected);
      Future<String> hash(String text) async =>
          (await Sha256().hash(utf8.encode(text))).bytes
              .map((b) => b.toRadixString(16).padLeft(2, '0'))
              .join();
      if (claims['v'] != 1 ||
          claims['schema_version'] != 1 ||
          claims['purpose'] !=
              (registration.releasedProtocol
                  ? 'released_mobile_branch_offline'
                  : 'mobile_branch_offline') ||
          claims['tenant_id'] != scope.tenantId ||
          claims['user_id'] != scope.userId ||
          claims['activation_id'] != scope.activationId ||
          claims['device_id'] != deviceId ||
          claims['mode'] != scope.mode ||
          claims['revision'] != scope.revision ||
          !exactIds(claims['branch_ids'], scope.branches.keys) ||
          !exactIds(claims['location_ids'], scope.locations.keys) ||
          !exactIds(claims['permissions'], scope.permissions) ||
          claims['session_sha256'] != await hash(registration.accessToken) ||
          claims['activation_lease_sha256'] !=
              await hash(registration.leaseToken)) {
        invalid();
      }
      final locations = claims['locations'];
      if (locations is! List || locations.length != scope.locations.length) {
        invalid();
      }
      final seen = <String>{};
      for (final row in locations) {
        if (row is! Map ||
            row['id'] is! String ||
            !seen.add(row['id'] as String) ||
            scope.locations[row['id']] == null ||
            scope.locations[row['id']]!.branchId != row['branch_id']) {
          invalid();
        }
      }
      final issued = claims['issued_at'], expires = claims['expires_at'];
      if (issued is! int ||
          expires is! int ||
          issued <= 0 ||
          expires <= issued ||
          expires - issued > maxLifetime.inSeconds ||
          expires > 253402300799) {
        invalid();
      }
      final issuedAt = DateTime.fromMillisecondsSinceEpoch(
        issued * 1000,
        isUtc: true,
      );
      final expiresAt = DateTime.fromMillisecondsSinceEpoch(
        expires * 1000,
        isUtc: true,
      );
      if (!registration.releasedProtocol) {
        final lease = await OfflineLeaseVerifier().verify(registration);
        if (issuedAt.isBefore(lease.issuedAt) ||
            expiresAt.isAfter(lease.expiresAt)) {
          invalid();
        }
      }
      if (expiresAt.isAfter(registration.leaseExpiresAt) ||
          expiresAt.isAfter(registration.accessExpiresAt) ||
          (registration.subscriptionExpiresAt != null &&
              expiresAt.isAfter(registration.subscriptionExpiresAt!)) ||
          now.isBefore(issuedAt) ||
          now.isBefore(lastSeen) ||
          !now.isBefore(expiresAt)) {
        invalid();
      }
      return VerifiedMobileBranchGrant._(scope, issuedAt, expiresAt, deviceId);
    } catch (_) {
      invalid();
    }
  }
}
