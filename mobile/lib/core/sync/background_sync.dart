import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:ui';

import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command_journal.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_pos_workspace.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/network/connection_profile_repository.dart';
import 'package:businessos_pharmacy/core/network/connection_route_resolver.dart';
import 'package:businessos_pharmacy/core/network/connectivity_monitor.dart';
import 'package:businessos_pharmacy/core/network/server_reachability.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/background_retry.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';
import 'package:flutter/widgets.dart';
import 'package:http/http.dart' as http;
import 'package:workmanager/workmanager.dart';

@pragma('vm:entry-point')
void backgroundSyncDispatcher() {
  Workmanager().executeTask((task, _) async {
    WidgetsFlutterBinding.ensureInitialized();
    DartPluginRegistrant.ensureInitialized();
    if (task != BackgroundSync.task) return true;
    try {
      await NativeSyncLock.initialize();
      final store = EncryptedSecureStore();
      final registrations = MobileRegistrationRepository(store);
      // Resubmit iOS processing before doing IO: OS expiration may destroy this
      // engine without running finally. Eligibility is checked again on launch.
      if (Platform.isIOS) {
        await Workmanager().registerProcessingTask(
          BackgroundSync.task,
          BackgroundSync.task,
          initialDelay: const Duration(hours: 1),
          constraints: Constraints(networkType: NetworkType.connected),
        );
      }
      return await NativeSyncLock.run(() async {
        final current = await registrations.load();
        if (current == null ||
            current.standalone ||
            await ReleasedMobileProtocol(store: store)
                .isOnlineOnlyCredential(current)) {
          await Workmanager().cancelByUniqueName(BackgroundSync.task);
          return true;
        }
        final identity = BackgroundSync.identity(current.toJson());
        final now = DateTime.now().toUtc();
        final prior = BackgroundRetry.decode(
          await store.read(BackgroundSync.retryKey),
          identity,
        );
        if (prior != null && now.isBefore(prior.notBefore)) return true;
        final attempt = (prior ?? BackgroundRetry(identity, 0, now)).next(now);
        await store.write(BackgroundSync.retryKey, attempt.encode());
        if (Platform.isIOS) await BackgroundSync.reconcile();
        if (await ConnectivityPlusMonitor().current() !=
            NetworkLinkState.connected) {
          return false;
        }
        final client = http.Client();
        PharmacyDatabase? database;
        try {
          if (current.releasedProtocol &&
              (current.branchAuthority != null ||
                  await store.read(MobileBranchGrantStore.storageKey) !=
                      null)) {
            final fresh = await ReleasedMobileProtocol(store: store)
                .refresh(client, current, const Duration(seconds: 20));
            if (!await registrations.replaceIfCurrent(current, fresh)) {
              return true;
            }
            final grants = MobileBranchGrantStore(
              store: store,
              registrations: registrations,
            );
            await grants.installCurrentReleased();
            final grant = await grants.authorize();
            final workspace = MobileBranchPosWorkspace.cloud(
              grants: grants,
              registrations: registrations,
              store: store,
              transport: HttpMobileSyncTransport(client),
            );
            await MobileBranchCommandJournal(
              grants,
              registrations,
              store,
              HttpMobileSyncTransport(client),
            ).retry(automatic: true);
            final elapsed = Stopwatch()..start();
            for (final branch
                in grant.scope.permissions.contains('pos.sell')
                    ? grant.scope.branches.keys
                    : <String>[]) {
              if (elapsed.elapsed > const Duration(seconds: 90)) return false;
              await workspace.reconcileRetainedSales(branch, maxBatches: 1);
              await workspace.syncSales(branch, maxBatches: 1);
            }
            await store.delete(BackgroundSync.retryKey);
            return true;
          }
          database = PharmacyDatabase.forScope(
            LocalDatabaseScope.forTenant(current.tenantId),
          );
          await MobileSyncEngine(
            registrationRepository: registrations,
            profileRepository: ConnectionProfileRepository(
              store,
              defaultCloudUri: AppEnvironment.current.apiBaseUri,
            ),
            routeResolver: ConnectionRouteResolver(
              (endpoint) async =>
                  await ServerReachabilityProbe(client, endpoint.uri).check() ==
                  ServerReachability.reachable,
            ),
            transport: HttpMobileSyncTransport(client),
            repository: MobileSyncRepository(database),
            executionBudget: const Duration(seconds: 90),
          ).syncNow();
          await store.delete(BackgroundSync.retryKey);
          return true;
        } finally {
          client.close();
          await database?.close();
        }
      });
    } on SyncLockBusy {
      // A foreground owner already has responsibility for this work.
      return true;
    } on Object catch (error) {
      AppFailures.instance.record(FailureArea.backgroundSync, error);
      // Never delete, re-key or acknowledge uncertain transactions. Android
      // retries with exponential backoff; iOS gets a fresh processing request.
      return false;
    }
  });
}

class BackgroundSync {
  static const task = 'com.darmaltoon.pharmacy.sync';
  static const retryKey = 'pharmacy.background.retry.v1';
  static String identity(Map<String, dynamic> value) => jsonEncode([
    value['tenant_id'],
    value['user_id'],
    value['activation_id'],
    value['device_id'],
  ]);
  static bool _initialized = false;

  static Future<void> initialize() async {
    if (!Platform.isAndroid && !Platform.isIOS) return;
    await NativeSyncLock.initialize();
    await Workmanager().initialize(backgroundSyncDispatcher);
    _initialized = true;
    MobileRegistrationRepository.onChanged = registrationChanged;
    await reconcile();
  }

  static Future<void> reconcile() async {
    if (!Platform.isAndroid && !Platform.isIOS) return;
    final current = await MobileRegistrationRepository(EncryptedSecureStore())
        .load();
    if (current == null ||
        current.standalone ||
        await ReleasedMobileProtocol().isOnlineOnlyCredential(current)) {
      await Workmanager().cancelByUniqueName(task);
      return;
    }
    final constraints = Constraints(networkType: NetworkType.connected);
    if (Platform.isAndroid) {
      await Workmanager().registerPeriodicTask(
        task,
        task,
        frequency: const Duration(minutes: 15),
        constraints: constraints,
        existingWorkPolicy: ExistingPeriodicWorkPolicy.keep,
        backoffPolicy: BackoffPolicy.exponential,
        backoffPolicyDelay: const Duration(minutes: 1),
      );
    } else {
      final retry = BackgroundRetry.decode(
        await EncryptedSecureStore().read(retryKey),
        identity(current.toJson()),
      );
      final remaining = retry?.notBefore.difference(DateTime.now().toUtc());
      await Workmanager().registerProcessingTask(
        task,
        task,
        initialDelay:
            remaining != null && remaining > const Duration(minutes: 15)
            ? remaining
            : const Duration(minutes: 15),
        constraints: constraints,
      );
    }
  }

  /// Scheduling failure cannot make foreground registration/logout fail.
  /// Every callback independently checks the active secure registration.
  static Future<void> registrationChanged() async {
    if (!_initialized) return;
    try {
      await reconcile();
    } on Object catch (error) {
      AppFailures.instance.record(FailureArea.backgroundSync, error);
      // A later app launch/resume retries registration with the OS scheduler.
    }
  }
}
