import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/network/connection_profile_repository.dart';
import 'package:businessos_pharmacy/core/network/connection_route_resolver.dart';
import 'package:businessos_pharmacy/core/network/connectivity_monitor.dart';
import 'package:businessos_pharmacy/core/network/deployment_mode.dart';
import 'package:businessos_pharmacy/core/network/server_reachability.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/background_sync.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

class ForegroundSyncFeedback extends Notifier<String?> {
  @override
  String? build() => null;
  void setMessage(String? message) {
    state = message;
  }
}

final foregroundSyncFeedbackProvider =
    NotifierProvider<ForegroundSyncFeedback, String?>(
      ForegroundSyncFeedback.new,
    );

/// Foreground only. Never starts a second sync, never posts with no enrolled
/// pharmacy, never schedules work while the app is suspended.
class ForegroundSync extends ConsumerStatefulWidget {
  const ForegroundSync({required this.child, super.key});
  final Widget child;
  @override
  ConsumerState<ForegroundSync> createState() => _ForegroundSyncState();
}

class _ForegroundSyncState extends ConsumerState<ForegroundSync>
    with WidgetsBindingObserver {
  Timer? _timer;
  StreamSubscription<NetworkLinkState>? _network;
  bool _active = true, _busy = false;
  NetworkLinkState _link = NetworkLinkState.unknown;
  DateTime? _lastAttempt;
  DateTime? _lastSuccess;
  String? _lastActivation;

  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
    _active =
        WidgetsBinding.instance.lifecycleState == null ||
        WidgetsBinding.instance.lifecycleState == AppLifecycleState.resumed;
    _network = ref
        .read(connectivityMonitorProvider)
        .watch()
        .listen(
          (state) {
            final changed = _link != state;
            _link = state;
            if (changed && state == NetworkLinkState.connected) {
              _lastAttempt = null;
              _lastSuccess = null;
              unawaited(_attempt());
            }
          },
          onError: (Object error) {
            reportAppFailure(FailureArea.foregroundSync, error);
            _link = NetworkLinkState.unknown;
          },
        );
    _timer = Timer.periodic(
      const Duration(minutes: 1),
      (_) => unawaited(_attempt()),
    );
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    _active = state == AppLifecycleState.resumed;
    if (_active) {
      unawaited(BackgroundSync.registrationChanged());
      _lastAttempt = null;
      _lastSuccess = null;
      unawaited(_attempt());
    }
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    _timer?.cancel();
    unawaited(_network?.cancel());
    super.dispose();
  }

  Future<void> _attempt() async {
    if (!mounted ||
        !_active ||
        _busy ||
        _link != NetworkLinkState.connected ||
        MobileSyncEngine.isRunning) {
      return;
    }
    final now = DateTime.now();
    if (_lastAttempt != null &&
        now.difference(_lastAttempt!) < const Duration(seconds: 30)) {
      return;
    }
    final enrolled = ref.read(mobileRegistrationProvider).value;
    if (enrolled == null || enrolled.standalone) {
      return;
    }
    _busy = true;
    _lastAttempt = now;
    final client = http.Client();
    var refreshed = false;
    try {
      final registrationRepo = ref.read(mobileRegistrationRepositoryProvider);
      final profileRepo = ConnectionProfileRepository(
        ref.read(secureStoreProvider),
        defaultCloudUri: AppEnvironment.current.apiBaseUri,
      );
      final profile = await profileRepo.load();
      if (!mounted ||
          !_active ||
          profile.mode == DeploymentMode.local &&
              profile.localEndpoint == null ||
          MobileSyncEngine.isRunning) {
        return;
      }
      final db = await ref.read(pharmacyDatabaseProvider.future);
      if (!mounted || !_active || MobileSyncEngine.isRunning) return;
      final local = MobileSyncRepository(db);
      final status = await local.status();
      if (_lastActivation == enrolled.activationId &&
          status.pending == 0 &&
          _lastSuccess != null &&
          now.difference(_lastSuccess!) < const Duration(minutes: 5)) {
        return;
      }
      final current = await registrationRepo.load();
      if (current == null ||
          current.tenantId != enrolled.tenantId ||
          current.userId != enrolled.userId ||
          current.activationId != enrolled.activationId) {
        return;
      }
      if (!mounted || !_active || MobileSyncEngine.isRunning) return;
      await MobileSyncEngine(
        registrationRepository: registrationRepo,
        profileRepository: profileRepo,
        routeResolver: ConnectionRouteResolver(
          (endpoint) async =>
              await ServerReachabilityProbe(client, endpoint.uri).check() ==
              ServerReachability.reachable,
        ),
        transport: HttpMobileSyncTransport(client),
        repository: local,
      ).syncNow();
      refreshed = true;
      if (mounted) {
        ref.read(foregroundSyncFeedbackProvider.notifier).setMessage(null);
      }
      _lastSuccess = DateTime.now();
      _lastActivation = enrolled.activationId;
    } catch (error) {
      reportAppFailure(FailureArea.foregroundSync, error);
      if (mounted) {
        ref
            .read(foregroundSyncFeedbackProvider.notifier)
            .setMessage(
              error is MobileSyncException ? error.message : "Synchronization could not finish. Open Sync Status to retry.",
            );
      }
      // Pending records remain durable and retry with their original keys.
    } finally {
      client.close();
      _busy = false;
      if (mounted && refreshed) ref.invalidate(mobileRegistrationProvider);
    }
  }

  @override
  Widget build(BuildContext context) {
    ref.listen(mobileRegistrationProvider, (previous, next) {
      unawaited(BackgroundSync.registrationChanged());
      if (previous?.value?.activationId != next.value?.activationId &&
          next.value != null) {
        WidgetsBinding.instance.addPostFrameCallback((_) {
          if (mounted) unawaited(_attempt());
        });
      }
    });
    return widget.child;
  }
}
