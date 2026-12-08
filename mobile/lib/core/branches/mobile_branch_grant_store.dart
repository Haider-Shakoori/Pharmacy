import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';

import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';

/// Staging-only secure persistence. No production caller is wired yet.
/// A single installation-wide record retains the clock and issuance floors
/// even when a grant is invalidated or a different user signs in.
class MobileBranchGrantStore {
  MobileBranchGrantStore({
    required this.store,
    required this.registrations,
    DateTime Function()? clock,
    ReleasedMobileProtocol? released,
  }) : clock = clock ?? DateTime.now,
       verifier = MobileOfflineBranchGrantVerifier(
         released: released ?? ReleasedMobileProtocol(store: store),
       );

  static const storageKey = 'pharmacy.mobile.branch_grant.v1';
  static bool _busy = false;
  final SecureStore store;
  final MobileRegistrationRepository registrations;
  final DateTime Function() clock;
  final MobileOfflineBranchGrantVerifier verifier;

  Future<T> _exclusive<T>(Future<T> Function() action) async {
    if (_busy) throw const FormatException('Branch authority is busy.');
    _busy = true;
    try {
      return await NativeSyncLock.run(action, domain: 'branch_grant');
    } finally {
      _busy = false;
    }
  }

  Future<MobileRegistration> _current() async {
    final registration = await registrations.load();
    if (registration == null ||
        registration.standalone ||
        registration.deviceId == null ||
        await store.read('installation_id') != registration.deviceId) {
      throw const FormatException('No current connected installation.');
    }
    return registration;
  }

  bool _same(MobileRegistration a, MobileRegistration b) =>
      a.tenantId == b.tenantId &&
      a.userId == b.userId &&
      a.activationId == b.activationId &&
      a.deviceId == b.deviceId &&
      a.accessToken == b.accessToken &&
      a.leaseToken == b.leaseToken &&
      a.leasePublicKey == b.leasePublicKey &&
      a.releasedProtocol == b.releasedProtocol &&
      a.offlineSessionToken == b.offlineSessionToken &&
      a.branchAuthority?['token'] == b.branchAuthority?['token'] &&
      a.permissions.toSet().length == b.permissions.toSet().length &&
      a.permissions.toSet().containsAll(b.permissions);

  Future<Map<String, dynamic>?> _read() async {
    final raw = await store.read(storageKey);
    if (raw == null) return null;
    final record = jsonDecode(raw);
    if (record is! Map<String, dynamic> ||
        record['v'] != 1 ||
        record['seen_ms'] is! int ||
        record['issued_ms'] is! int ||
        (record['seen_ms'] as int) < 0 ||
        (record['issued_ms'] as int) < 0 ||
        (record['issued_ms'] as int) > (record['seen_ms'] as int)) {
      throw const FormatException('Protected branch authority is invalid.');
    }
    return record;
  }

  Future<void> _save(Map<String, dynamic> record) =>
      store.write(storageKey, jsonEncode(record));

  /// Install only the authority returned with the current device-proof
  /// registration/refresh. An omitted response grant cannot extend an old one.
  Future<void> installCurrentReleased() async {
    final registration = await _current();
    final bundle = registration.branchAuthority;
    if (!registration.releasedProtocol ||
        bundle == null ||
        bundle['token'] is! String ||
        bundle['scope'] is! Map<String, dynamic>) {
      throw const FormatException('No current released branch authority.');
    }
    await installOnline(
      token: bundle['token'] as String,
      previewScope: bundle['scope'] as Map<String, dynamic>,
    );
  }

  void _requireCurrentBundle(MobileRegistration registration, String token) {
    if (registration.releasedProtocol &&
        registration.branchAuthority?['token'] != token) {
      throw const FormatException('Current released branch authority changed.');
    }
  }

  /// Only call with a freshly authenticated HTTPS response. Do not accept
  /// imported files, user input, or cached responses as an online refresh.
  Future<void> installOnline({
    required String token,
    required Map<String, dynamic> previewScope,
  }) => _exclusive(() async {
    final registration = await _current();
    _requireCurrentBundle(registration, token);
    final record = await _read();
    final now = clock().toUtc();
    final seen = record?['seen_ms'] as int? ?? 0;
    final previousIssued = record?['issued_ms'] as int? ?? 0;
    final scope = MobileBranchScope.fromJson(previewScope, registration);
    final grant = await verifier.verify(
      token: token,
      registration: registration,
      scope: scope,
      now: now,
      lastSeen: DateTime.fromMillisecondsSinceEpoch(seen, isUtc: true),
    );
    final issued = grant.issuedAt.millisecondsSinceEpoch;
    // Never resurrect a revoked or replaced grant, including equal-second
    // issuance. An identical active grant may be revalidated.
    if (issued <= previousIssued && record?['token'] != token) {
      throw const FormatException('Branch grant is not newer.');
    }
    if (!_same(registration, await _current())) {
      throw const FormatException('Branch session changed.');
    }
    await _save({
      'v': 1,
      'seen_ms': now.millisecondsSinceEpoch,
      'issued_ms': issued,
      'token': token,
      'scope': previewScope,
    });
  });

  /// Reverify the stored signature and clock on every authorization request.
  /// Callers must not retain the returned authority across operations.
  Future<VerifiedMobileBranchGrant> authorize() => _exclusive(() async {
    final registration = await _current();
    final record = await _read();
    if (record == null ||
        record['token'] is! String ||
        record['scope'] is! Map<String, dynamic>) {
      throw const FormatException('No protected branch grant.');
    }
    _requireCurrentBundle(registration, record['token'] as String);
    final now = clock().toUtc();
    final scope = MobileBranchScope.fromJson(
      record['scope'] as Map<String, dynamic>,
      registration,
    );
    final grant = await verifier.verify(
      token: record['token'] as String,
      registration: registration,
      scope: scope,
      now: now,
      lastSeen: DateTime.fromMillisecondsSinceEpoch(
        record['seen_ms'] as int,
        isUtc: true,
      ),
    );
    if (grant.issuedAt.millisecondsSinceEpoch != record['issued_ms'] ||
        !_same(registration, await _current())) {
      throw const FormatException('Branch session changed.');
    }
    await _save({...record, 'seen_ms': now.millisecondsSinceEpoch});
    return grant;
  });

  /// On authoritative revocation/logout, retain issuance and clock floors.
  /// No business records, databases or outbox events are modified.
  Future<void> invalidate() => _exclusive(() async {
    final record = await _read();
    final now = clock().toUtc().millisecondsSinceEpoch;
    final seen = record?['seen_ms'] as int? ?? 0;
    // Reject previously issued grants even if they have never been installed.
    final floor = now > seen ? now : seen;
    await _save({'v': 1, 'seen_ms': floor, 'issued_ms': floor});
  });
}
