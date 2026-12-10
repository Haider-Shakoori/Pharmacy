import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_clock.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';
import 'package:http/http.dart' as http;

/// Licensing-only verification: never sends the pharmacy outbox, medicines,
/// sales, or other operational data. Foreground timer plus immediate resume.
class ReleasedMobileVerificationWorker {
  ReleasedMobileVerificationWorker(
    this.repository,
    this.store,
    this.onChanged, {
    http.Client? client,
    ReleasedMobileProtocol? protocol,
  }) : _client = client ?? http.Client(),
       _protocol = protocol ?? ReleasedMobileProtocol(store: store);

  final MobileRegistrationRepository repository;
  final SecureStore store;
  final void Function() onChanged;
  final http.Client _client;
  final ReleasedMobileProtocol _protocol;
  final Stopwatch _elapsed = Stopwatch()..start();
  Timer? _timer;
  String? _lastIdentity;
  int? _lastAttempt;
  bool _lastSuccess = false;
  bool _busy = false;
  bool _resumePending = false;
  bool _paused = true;
  bool _disposed = false;

  void resume() {
    if (_disposed) return;
    _paused = false;
    _timer ??= Timer.periodic(
      const Duration(seconds: 60),
      (_) => unawaited(check()),
    );
    unawaited(check(forceOnline: true));
  }

  void pause() {
    _paused = true;
    _timer?.cancel();
    _timer = null;
    _resumePending = false;
  }

  Future<void> check({bool forceOnline = false}) async {
    if (_disposed) return;
    try {
      await NativeSyncLock.run(() => _check(forceOnline: forceOnline));
    } on SyncLockBusy {
      // The active foreground/background sync refreshes its own authority.
      if (forceOnline && !_disposed && !_paused) _resumePending = true;
      return;
    }
    if (_resumePending && !_disposed && !_paused) {
      _resumePending = false;
      // Yield after the native lock is released so a coalesced resume
      // cannot reenter the in-flight worker's completion microtask.
      await Future<void>.delayed(Duration.zero);
      if (!_disposed && !_paused) await check(forceOnline: true);
    }
  }

  Future<void> _check({bool forceOnline = false}) async {
    if (_disposed) return;
    if (_busy) {
      // A 60-second tick may be in flight when the app returns to foreground.
      // Coalesce resume requests into one follow-up instead of dropping them.
      _resumePending = _resumePending || forceOnline;
      return;
    }
    _busy = true;
    try {
      final registration = await repository.load();
      if (registration == null ||
          registration.standalone ||
          !registration.releasedProtocol) {
        _lastIdentity = null;
        _lastAttempt = null;
        return;
      }
      final identity =
          '${registration.tenantId}/${registration.activationId}/'
          '${registration.userId}/${registration.deviceId ?? ''}';
      final stamp = _elapsed.elapsed.inSeconds;
      final due =
          forceOnline ||
          identity != _lastIdentity ||
          _lastAttempt == null ||
          stamp - _lastAttempt! >= (_lastSuccess ? 21600 : 300);
      _lastIdentity = identity;
      try {
        final claims = await _protocol.verifyRegistration(
          registration,
          requireOffline: false,
        );
        await ReleasedMobileClock.observe(
          store,
          ReleasedMobileClock.anchorKey(registration),
          DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000,
          issuedEpoch: claims['issued_at'] as int,
        );
      } on Object {
        // Invalid local authority cannot authorize a write. Online recovery
        // is attempted below; a cached rejection is not removed by this check.
      }
      if (!due || _disposed) return;
      _lastAttempt = stamp;
      _lastSuccess = false;
      try {
        final fresh = await _protocol.refresh(
          _client,
          registration,
          const Duration(seconds: 15),
        );
        if (_disposed) return;
        if (await repository.replaceIfCurrent(registration, fresh)) {
          _lastSuccess = true;
          _lastAttempt = _elapsed.elapsed.inSeconds;
          onChanged();
        }
      } on Object {
        // Protocol persists authoritative denial; temporary network failure
        // cannot extend the signed cached lease. Next retry is five minutes.
        if (!_disposed) onChanged();
      }
    } on Object {
      // Secure-store failures cannot create new authority or extend a lease.
      // Avoid unhandled lifecycle timer errors, including during shutdown.
      if (!_disposed) onChanged();
    } finally {
      _busy = false;
    }
  }

  void dispose() {
    _disposed = true;
    pause();
    _client.close();
  }
}
