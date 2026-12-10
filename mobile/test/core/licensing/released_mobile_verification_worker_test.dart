import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_verification_worker.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;

class _Store implements SecureStore {
  final values = <String, String>{};

  @override
  Future<String?> read(String key) async => values[key];

  @override
  Future<void> write(String key, String value) async {
    values[key] = value;
  }

  @override
  Future<void> delete(String key) async {
    values.remove(key);
  }
}

class _Protocol extends ReleasedMobileProtocol {
  _Protocol(SecureStore store) : super(store: store);

  final firstStarted = Completer<void>();
  final firstMayFinish = Completer<void>();
  final secondStarted = Completer<void>();
  int refreshes = 0;

  @override
  Future<Map<String, dynamic>> verifyRegistration(
    MobileRegistration value, {
    required bool requireOffline,
    bool liveAccess = false,
  }) async => {'issued_at': 1000};

  @override
  Future<MobileRegistration> refresh(
    http.Client client,
    MobileRegistration current,
    Duration timeout,
  ) async {
    refreshes++;
    if (refreshes == 1) {
      firstStarted.complete();
      await firstMayFinish.future;
    } else if (refreshes == 2) {
      secondStarted.complete();
    }
    return current;
  }
}

void main() {
  test('standalone registrations never enter online verification', () async {
    final store = _Store();
    final protocol = _Protocol(store);
    final repository = MobileRegistrationRepository(store);
    final now = DateTime.now().toUtc();
    await repository.save(
      MobileRegistration(
        tenantId: 'synthetic-standalone',
        tenantName: 'Synthetic pharmacy',
        activationId: 'activation',
        accessToken: 'test-access',
        accessExpiresAt: now.add(const Duration(minutes: 15)),
        leaseToken: 'test-lease',
        leaseExpiresAt: now.add(const Duration(hours: 1)),
        userId: 'synthetic-owner',
        userName: 'Test owner',
        userEmail: 'owner@example.test',
        permissions: const [],
        deviceId: 'synthetic-device',
        standalone: true,
        // Inconsistent saved flags must not opt into connected verification.
        releasedProtocol: true,
      ),
    );
    var changes = 0;
    final worker = ReleasedMobileVerificationWorker(
      repository,
      store,
      () => changes++,
      protocol: protocol,
    );
    addTearDown(worker.dispose);

    await worker.check(forceOnline: true);
    expect(protocol.refreshes, 0);
    expect(changes, 0);
    expect((await repository.load())?.leaseToken, 'test-lease');
  });

  for (final pauseBeforeCompletion in [false, true]) {
    test(
      'resume during a check is coalesced; pause=$pauseBeforeCompletion',
      () async {
        final store = _Store();
        final protocol = _Protocol(store);
        final repository = MobileRegistrationRepository(store);
        final now = DateTime.now().toUtc();
        await repository.save(
          MobileRegistration(
            tenantId: 'synthetic-tenant',
            tenantName: 'Synthetic pharmacy',
            activationId: 'activation',
            accessToken: 'test-access',
            accessExpiresAt: now.add(const Duration(minutes: 15)),
            leaseToken: 'test-lease',
            leaseExpiresAt: now.add(const Duration(hours: 1)),
            userId: 'synthetic-owner',
            userName: 'Test owner',
            userEmail: 'owner@example.test',
            permissions: const [],
            deviceId: 'synthetic-device',
            releasedProtocol: true,
          ),
        );
        final worker = ReleasedMobileVerificationWorker(
          repository,
          store,
          () {},
          protocol: protocol,
        );
        addTearDown(worker.dispose);

        final first = worker.check();
        await protocol.firstStarted.future;
        worker.resume();
        worker.resume();
        if (pauseBeforeCompletion) worker.pause();
        protocol.firstMayFinish.complete();
        await first;

        if (pauseBeforeCompletion) {
          // A normal tick after the first success is not due for six hours.
          await worker.check();
          expect(protocol.refreshes, 1);
        } else {
          await protocol.secondStarted.future.timeout(
            // Hosted runners can be busy while the coalesced follow-up is
            // scheduled; this remains a bounded deterministic wait.
            const Duration(seconds: 10),
          );
          expect(protocol.refreshes, 2);
        }
      },
    );
  }
}
