import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_verifier.dart';
import 'package:businessos_pharmacy/core/network/connection_profile_repository.dart';
import 'package:businessos_pharmacy/core/network/connection_route_resolver.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

class MobileSyncEngine {
  MobileSyncEngine({
    required this.registrationRepository,
    required this.profileRepository,
    required this.routeResolver,
    required this.transport,
    required this.repository,
    this.executionBudget,
    this.requireBranchScope = const bool.fromEnvironment(
      'DARMALTOON_BRANCH_PREVIEW',
    ),
  });

  final MobileRegistrationRepository registrationRepository;
  final ConnectionProfileRepository profileRepository;
  final ConnectionRouteResolver routeResolver;
  final MobileSyncTransport transport;
  final MobileSyncRepository repository;
  final bool requireBranchScope;
  final Duration? executionBudget;
  Stopwatch? _elapsed;

  static bool _running = false;
  static bool get isRunning => _running;

  static Future<T> exclusiveLocalMaintenance<T>(
    Future<T> Function() action,
  ) async {
    if (_running) {
      throw const MobileSyncException('Synchronization is already running.');
    }
    _running = true;
    try {
      return await NativeSyncLock.run(action);
    } finally {
      _running = false;
    }
  }

  Future<SyncRunResult> syncNow() async {
    if (_running) {
      throw const MobileSyncException('Synchronization is already running.');
    }
    _running = true;
    try {
      _elapsed = Stopwatch()..start();
      return await NativeSyncLock.run(_run);
    } finally {
      _running = false;
    }
  }

  bool _sameIdentity(MobileRegistration a, MobileRegistration b) =>
      a.tenantId == b.tenantId &&
      a.userId == b.userId &&
      a.activationId == b.activationId &&
      (a.deviceId == null || a.deviceId == b.deviceId);

  Future<void> _assertCurrent(MobileRegistration expected) async {
    if (executionBudget != null && _elapsed!.elapsed >= executionBudget!) {
      throw const MobileSyncException(
        'Synchronization paused; pending work will resume.',
      );
    }
    final latest = await registrationRepository.load();
    if (latest == null ||
        !_sameIdentity(expected, latest) ||
        latest.accessToken != expected.accessToken) {
      throw const MobileSyncException(
        'Device registration changed during synchronization.',
      );
    }
  }

  Future<SyncRunResult> _run() async {
    final MobileRegistration? current = await registrationRepository.load();
    if (current == null) {
      throw const MobileSyncException(
        'Register this device before synchronization.',
      );
    }

    if (current.branchAuthority != null) {
      throw const MobileSyncException(
        'Use the isolated branch workspace to synchronize. Pending transactions were retained.',
      );
    }
    if (current.standalone) {
      throw const MobileSyncException(
        "Standalone records are local and cannot be synchronized to another authority.",
      );
    }
    final profile = await const RegisteredServerPolicy().bindVerified(
      await profileRepository.load(),
      current,
    );
    final route = await routeResolver.resolve(profile);
    final ServerEndpoint? endpoint = current.releasedProtocol
        ? ReleasedMobileProtocol.endpoint
        : route.endpoint;

    if (endpoint == null) {
      throw const MobileSyncException(
        'No configured pharmacy server is reachable.',
      );
    }

    final delegated = !RegisteredServerPolicy.sameOrigin(
      endpoint.uri,
      const RegisteredServerPolicy().requireCloud(current),
    );
    // A LAN authority verifies the cloud-issued lease/token; it cannot renew
    // them without the cloud signing key. Never send the cloud bearer there.
    final MobileRegistration registration = delegated
        ? current
        : await transport.refreshSession(
            endpoint: endpoint,
            registration: current,
          );
    if (!_sameIdentity(current, registration)) {
      throw const MobileSyncException(
        'Session refresh returned a different pharmacy identity.',
      );
    }
    if (current.leasePublicKey != null &&
        current.leasePublicKey != registration.leasePublicKey) {
      throw const MobileSyncException(
        'License signing key changed. Re-register through the trusted pharmacy server.',
      );
    }
    if (current.releasedProtocol != registration.releasedProtocol ||
        (current.releasedProtocol && delegated)) {
      throw const MobileSyncException(
        'The released mobile protocol cannot be downgraded or delegated.',
      );
    }
    if (registration.releasedProtocol) {
      await ReleasedMobileProtocol().verifyRegistration(
        registration,
        requireOffline: false,
        liveAccess: true,
      );
    } else {
      final claims = await OfflineLeaseVerifier().verify(registration);
      final now = DateTime.now().toUtc();
      if (!now.isBefore(claims.expiresAt) ||
          now.add(const Duration(minutes: 5)).isBefore(claims.issuedAt) ||
          registration.leaseExpired ||
          registration.accessExpired) {
        throw const MobileSyncException('The refreshed session is expired.');
      }
    }
    if (registration.branchAuthority != null) {
      throw const MobileSyncException(
        'Branch authorization requires isolated local storage. Pending transactions were retained.',
      );
    }
    await _assertCurrent(current);
    if (!delegated &&
        !await registrationRepository.replaceIfCurrent(current, registration)) {
      throw const MobileSyncException(
        'The active registration changed during verification. Retry synchronization.',
      );
    }

    if (requireBranchScope || registration.releasedProtocol) {
      // Staging gate: the existing tenant-wide cache must never receive an
      // assigned user's branch-scoped records. Preserve the entire outbox.
      final scopedTransport = transport;
      if (delegated || scopedTransport is! MobileBranchScopeTransport) {
        throw const MobileSyncException(
          'Branch authorization must be checked on the cloud before synchronization.',
        );
      }
      final scope = await (scopedTransport as MobileBranchScopeTransport)
          .branchScope(registration: registration);
      await _assertCurrent(registration);
      if (scope.mode != 'all' || !scope.hasCurrentPermissions(registration)) {
        throw const MobileSyncException(
          'Branch access requires isolated local storage. Pending transactions were retained.',
        );
      }
    }

    if (registration.supportsInvoicePayments) {
      await repository.upgradeLegacyPaymentRequests();
    }
    int pushed = 0;
    int rejected = 0;
    int pulled = 0;

    for (var batch = 0; batch < 20; batch++) {
      await _assertCurrent(registration);
      final List<SyncOutboxEvent> events = await repository.pendingOutbox(
        allowMobilePayments: registration.supportsInvoicePayments,
        allowCatalogRequests: registration.supportsCatalogRequests,
        allowWriteOffs: registration.supportsInventoryWriteOff,
        allowCreditSales: registration.supportsCreditSales,
      );
      if (events.isEmpty) break;
      final Set<String> eventKeys = events
          .map((event) => event.idempotencyKey)
          .toSet();
      if (eventKeys.length != events.length) {
        throw const MobileSyncException(
          'The local synchronization queue contains duplicate event keys.',
        );
      }
      try {
        await repository.markSending(events);
        final List<SyncPushResult> results = await transport.push(
          endpoint: endpoint,
          registration: registration,
          events: events,
        );
        await _assertCurrent(registration);
        final Map<String, SyncPushResult> byKey = <String, SyncPushResult>{};
        final Set<String> requestedKeys = events
            .map((event) => event.idempotencyKey)
            .toSet();
        for (final SyncPushResult result in results) {
          if (!requestedKeys.contains(result.idempotencyKey) ||
              byKey.containsKey(result.idempotencyKey)) {
            throw const MobileSyncException(
              'The server returned duplicate or unexpected acknowledgements. '
              'The pending transactions will be retried safely.',
            );
          }
          byKey[result.idempotencyKey] = result;
        }

        // Validate every acknowledgement before applying any local outcome.
        // An incomplete response can be retried, but a malformed response
        // must not partially acknowledge sales before failing validation.
        for (final SyncOutboxEvent event in events) {
          final SyncPushResult? result = byKey[event.idempotencyKey];
          if (result != null &&
              result.accepted &&
              (event.eventType == 'sale.completed' ||
                  event.eventType == 'goods_receipt.create' ||
                  event.eventType == 'mobile.medicine.create' ||
                  event.eventType == 'mobile.inventory.write_off' ||
                  event.eventType.startsWith('mobile.') &&
                      event.eventType.endsWith('.payment')) &&
              (result.serverId == null || result.serverId!.trim().isEmpty)) {
            throw const MobileSyncException(
              'An accepted transaction acknowledgement is missing its server ID. '
              'Pending transactions will be retried safely.',
            );
          }
        }

        for (final SyncOutboxEvent event in events) {
          final SyncPushResult? result = byKey[event.idempotencyKey];
          if (result == null) {
            await repository.reject(
              event,
              SyncPushResult(
                idempotencyKey: event.idempotencyKey,
                status: 'rejected',
                code: 'missing_acknowledgement',
                message: 'The server did not acknowledge this event.',
                retryable: true,
              ),
            );
            continue;
          }

          if (result.accepted) {
            await repository.acknowledge(event, result);
            pushed += 1;
          } else {
            await repository.reject(event, result);
            if (!result.retryable) {
              rejected += 1;
            }
          }
        }
      } catch (error) {
        // Do not leave outbox events in the sending state if the transport
        // throws an unexpected exception. Preserve their idempotency keys
        // and schedule a retry without posting inventory locally.
        await repository.retryTransportFailure(events, error.toString());
        rethrow;
      }
    }

    final incompleteStreams = <String>[];
    final failedStreams = <String>[];
    for (final String stream in <String>[
      'medicines',
      'inventory',
      'customers',
      'suppliers',
      'purchase_orders',
      'stock_locations',
      if (registration.supportsInventoryWriteOff &&
          registration.permissions.any(
            (p) => [
              'inventory.manage',
              'inventory.adjust',
              'reports.view',
            ].contains(p),
          ))
        'stock_movements',
      if (registration.permissions.any(
        (p) => [
          'pos.sell',
          'daily_closing.perform',
          'daily_closing.approve',
        ].contains(p),
      ))
        'cashier_shifts',
      if (registration.permissions.any(
        (p) => [
          'daily_closing.perform',
          'daily_closing.approve',
          'accounting.manage',
        ].contains(p),
      ))
        'daily_closings',
      if (registration.permissions.any(
        (p) => [
          'customers.manage',
          'pos.sell',
          'accounting.manage',
          'reports.view',
        ].contains(p),
      ))
        'sales',
      if (registration.supportsInvoicePayments &&
          registration.permissions.any(
            (p) => [
              'customers.manage',
              'pos.sell',
              'accounting.manage',
              'reports.view',
            ].contains(p),
          ))
        'customer_settlements',
      if (registration.permissions.any(
        (p) => [
          'purchases.manage',
          'purchases.pay',
          'accounting.manage',
          'reports.view',
        ].contains(p),
      )) ...[
        'purchase_invoices',
        'supplier_payments',
      ],
    ]) {
      await _assertCurrent(registration);
      try {
        await repository.prepareMetadataBackfill(stream);
        String? cursor = await repository.checkpoint(stream);
        int pageCount = 0;
        final replayBoundary =
            cursor != null && !await repository.hasIncompletePage(stream);
        final Set<String> seenCursors = <String>{
          if (!replayBoundary && cursor != null) cursor,
        };
        const int maxPagesPerStream = 50;

        while (pageCount < maxPagesPerStream) {
          final SyncPullPage page = await transport.pull(
            endpoint: endpoint,
            registration: registration,
            stream: stream,
            cursor: cursor,
            replayBoundary: pageCount == 0 && replayBoundary,
          );

          if (page.stream != stream) {
            throw MobileSyncException(
              'Synchronization returned the wrong stream for $stream.',
            );
          }
          if (page.hasMore &&
              (page.nextCursor == null ||
                  page.nextCursor!.trim().isEmpty ||
                  seenCursors.contains(page.nextCursor) ||
                  (page.nextCursor == cursor &&
                      !(pageCount == 0 && replayBoundary)))) {
            throw MobileSyncException(
              'Synchronization returned an invalid continuation cursor for '
              '$stream. Local data was not changed for this page.',
            );
          }

          await _assertCurrent(registration);
          await repository.applyPullPage(page);
          pulled += page.data.length;
          cursor = page.nextCursor;
          if (cursor != null) seenCursors.add(cursor);
          pageCount += 1;

          if (!page.hasMore) {
            break;
          }
          if (pageCount == maxPagesPerStream) {
            incompleteStreams.add(stream);
          }
        }
      } on MobileSyncException catch (error) {
        if (error.statusCode == 401) rethrow;
        // Do not mark a failed page complete or advance its cursor. Continue
        // independent streams, and report partial synchronization explicitly.
        failedStreams.add('$stream: ${error.message}');
      } on FormatException catch (error) {
        // applyPullPage is transactional. Keep its previous cursor and
        // continue other streams instead of aborting all remaining pulls.
        failedStreams.add('$stream: ${error.message}');
      }
    }

    if (failedStreams.isNotEmpty) {
      throw MobileSyncException(
        "Partial synchronization. ${failedStreams.join("; ")}",
      );
    }
    if (incompleteStreams.isNotEmpty) {
      throw MobileSyncException(
        "Synchronization incomplete for: ${incompleteStreams.join(", ")}. Run Sync Now again to continue.",
      );
    }
    return SyncRunResult(
      pushed: pushed,
      rejected: rejected,
      pulled: pulled,
      status: await repository.status(),
    );
  }
}
