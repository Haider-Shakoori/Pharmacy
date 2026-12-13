import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/network/connection_profile_repository.dart';
import 'package:businessos_pharmacy/core/network/connection_route_resolver.dart';
import 'package:businessos_pharmacy/core/network/server_reachability.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/branches/presentation/branch_scope_preview.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/sync/application/foreground_sync.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

class SyncStatusCard extends ConsumerStatefulWidget {
  const SyncStatusCard({super.key});

  @override
  ConsumerState<SyncStatusCard> createState() => _SyncStatusCardState();
}

class _SyncStatusCardState extends ConsumerState<SyncStatusCard> {
  SyncStatusSnapshot? _status;
  List<RejectedMobileRequest> _rejected = [];
  List<RejectedMobileRequest> _rejectedSales = [];
  bool _loading = true;
  bool _syncing = false;
  String? _message;
  String? _error;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    try {
      final PharmacyDatabase database = await ref.read(
        pharmacyDatabaseProvider.future,
      );
      final repo = MobileSyncRepository(database);
      final status = await repo.status();
      final user = await ref.read(mobileRegistrationRepositoryProvider).load();
      final rejected = user == null
          ? <RejectedMobileRequest>[]
          : await repo.rejectedRequests(user.userId);

      final rejectedSales = user == null
          ? <RejectedMobileRequest>[]
          : await repo.rejectedSales(user.userId);
      if (!mounted) {
        return;
      }

      setState(() {
        _status = status;
        _rejectedSales = rejectedSales;
        _rejected = rejected;
        _loading = false;
      });
    } on Object catch (error) {
      reportAppFailure(FailureArea.foregroundSync, error);
      if (!mounted) {
        return;
      }
      setState(() {
        _loading = false;
        _error = failureMessage(context, classifyFailure(error));
      });
    }
  }

  Future<void> _syncNow() async {
    if (!mounted || _syncing || MobileSyncEngine.isRunning) return;
    final AppStrings strings = AppStrings.of(context);
    final http.Client client = http.Client();

    setState(() {
      _syncing = true;
      _error = null;
      _message = null;
    });

    try {
      final PharmacyDatabase database = await ref.read(
        pharmacyDatabaseProvider.future,
      );
      final SecureStore store = ref.read(secureStoreProvider);
      final MobileSyncRepository repository = MobileSyncRepository(database);
      final ConnectionProfileRepository profileRepository =
          ConnectionProfileRepository(
            store,
            defaultCloudUri: AppEnvironment.current.apiBaseUri,
          );

      final ConnectionRouteResolver resolver = ConnectionRouteResolver((
        endpoint,
      ) async {
        final ServerReachability state = await ServerReachabilityProbe(
          client,
          endpoint.uri,
        ).check();
        return state == ServerReachability.reachable;
      });

      final MobileSyncEngine engine = MobileSyncEngine(
        registrationRepository: ref.read(mobileRegistrationRepositoryProvider),
        profileRepository: profileRepository,
        routeResolver: resolver,
        transport: HttpMobileSyncTransport(client),
        repository: repository,
      );

      final SyncRunResult result = await engine.syncNow();
      if (!mounted) return;
      ref.invalidate(mobileRegistrationProvider);
      ref.read(foregroundSyncFeedbackProvider.notifier).setMessage(null);

      if (!mounted) {
        return;
      }

      setState(() {
        _syncing = false;
        _status = result.status;
        _message =
            '${strings.syncCompleted}: '
            '${result.pushed} ${strings.syncPushed}, '
            '${result.pulled} ${strings.syncPulled}. '
            '${strings.syncRejected}: ${result.status.rejected}.';
      });
    } on MobileSyncException catch (error) {
      reportAppFailure(FailureArea.foregroundSync, error);
      if (!mounted) {
        return;
      }
      setState(() {
        _syncing = false;
        _error = failureMessage(context, classifyFailure(error));
      });
    } on Object catch (error) {
      reportAppFailure(FailureArea.foregroundSync, error);
      if (!mounted) {
        return;
      }
      setState(() {
        _syncing = false;
        _error = failureMessage(context, classifyFailure(error));
      });
    } finally {
      client.close();
      if (mounted) {
        await _load();
      }
    }
  }

  Future<void> _archive(
    RejectedMobileRequest request,
    MobileRegistration user,
  ) async {
    if (_syncing || MobileSyncEngine.isRunning) return;
    final approved = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(
          medicineText(
            ctx,
            'Archive rejected request',
            'بایگانی درخواست ردشده',
            'رد شوې غوښتنه زېرمه کړئ',
          ),
        ),
        content: Text(
          medicineText(
            ctx,
            'Confirm only after checking on the pharmacy server that this request was not posted. The original request is retained for audit. No money or stock will be changed.',
            'فقط پس از بررسی در سرور که درخواست ثبت نشده، تایید کنید. درخواست اصلی محفوظ می‌ماند. پول و موجودی تغییر نمی‌کند.',
            'یوازې له سرور کتنې وروسته تایید کړئ چې غوښتنه نه ده ثبت شوې. اصلي غوښتنه ساتل کېږي. پیسې او زېرمه نه بدلېږي.',
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(
              medicineText(
                ctx,
                'Verified — archive',
                'بررسی شد — بایگانی',
                'تایید شو — زېرمه',
              ),
            ),
          ),
        ],
      ),
    );
    if (approved != true || !mounted || MobileSyncEngine.isRunning) return;
    try {
      final current = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      if (current == null ||
          current.tenantId != user.tenantId ||
          current.userId != user.userId ||
          current.activationId != user.activationId) {
        throw StateError('Registration changed.');
      }
      final db = await ref.read(pharmacyDatabaseProvider.future);
      await MobileSyncRepository(db)
          .archiveRejectedRequest(request.key, user.userId);
      if (mounted) await _load();
    } catch (error) {
      reportAppFailure(FailureArea.foregroundSync, error);
      if (mounted) {
        setState(
          () => _error = failureMessage(context, classifyFailure(error)),
        );
      }
    }
  }

  Future<void> _correctSale(RejectedMobileRequest sale, MobileRegistration user) async {
    if (_syncing || MobileSyncEngine.isRunning) return;
    String reference = '';
    final approved = await showDialog<bool>(
      context: context,
      builder: (ctx) => StatefulBuilder(
        builder: (ctx, update) => AlertDialog(
          title: Text(medicineText(ctx, 'Correct & retry', 'اصلاح و تلاش دوباره', 'سمون او بیا هڅه')),
          content: TextField(
            maxLength: 120,
            decoration: InputDecoration(labelText: medicineText(ctx, 'Genuine prescription reference', 'شماره نسخه واقعی', 'د اصلي نسخې شمېره')),
            onChanged: (value) => update(() => reference = value.trim()),
          ),
          actions: [
            TextButton(onPressed: () => Navigator.pop(ctx, false), child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel)),
            FilledButton(
              onPressed: reference.isEmpty || reference.length > 120 ? null : () => Navigator.pop(ctx, true),
              child: Text(medicineText(ctx, 'Verify & queue', 'بررسی و ارسال به صف', 'تایید او کتار ته لېږل')),
            ),
          ],
        ),
      ),
    );
    if (approved != true || !mounted || _syncing) return;
    final client = http.Client();
    setState(() { _syncing = true; _error = null; _message = null; });
    try {
      await MobileSyncEngine.exclusiveLocalMaintenance(() async {
        final registrations = ref.read(mobileRegistrationRepositoryProvider);
        final current = await registrations.load();
        if (current == null || current.standalone ||
            current.tenantId != user.tenantId || current.userId != user.userId ||
            current.activationId != user.activationId || current.deviceId != user.deviceId ||
            !current.permissions.contains('pos.sell')) {
          throw StateError('Registration changed.');
        }
        final db = await ref.read(pharmacyDatabaseProvider.future);
        await MobileSyncRepository(db).correctRejectedPrescriptionSale(
          sale.key, current.userId, reference,
          verifyUnposted: (key, location) async {
            await HttpMobileSyncTransport(client).verifyUnpostedSale(
              registration: current, key: key, location: location,
            );
            final latest = await registrations.load();
            if (latest == null || latest.tenantId != current.tenantId ||
                latest.userId != current.userId || latest.activationId != current.activationId ||
                latest.deviceId != current.deviceId || latest.accessToken != current.accessToken) {
              throw StateError('Registration changed during verification.');
            }
          },
        );
      });
      if (mounted) setState(() => _message = medicineText(context, 'Original sale queued. Sync now.', 'فروش اصلی در صف است؛ همگام کنید.', 'اصلي پلور په کتار کې دی؛ همغږي کړئ.'));
    } catch (error) {
      reportAppFailure(FailureArea.foregroundSync, error);
      if (mounted) setState(() => _error = medicineText(context, 'Recovery could not be verified. Original sale retained.', 'بازیابی تایید نشد؛ فروش اصلی محفوظ است.', 'بیا رغونه تایید نه شوه؛ اصلي پلور ساتل شوی.'));
    } finally {
      client.close();
      if (mounted) {
        setState(() => _syncing = false);
        await _load();
      }
    }
  }

  Future<void> _cancelTestSale(
    RejectedMobileRequest sale,
    MobileRegistration user,
  ) async {
    if (_syncing ||
        MobileSyncEngine.isRunning ||
        !user.permissions.contains('pos.sell')) {
      return;
    }
    final approved = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: Text(
          medicineText(
            ctx,
            'Cancel unposted test sale',
            'لغو فروش آزمایشی ثبت‌نشده',
            'ناثبت شوی ازمایښتي پلور لغوه کړئ',
          ),
        ),
        content: Text(
          '${sale.key}\n\n'
          '${medicineText(ctx, 'Only confirm after verifying this exact ID is not posted on the pharmacy server and no customer payment needs reconciliation. The audit record will remain. Affected stock must be synchronized again.', 'فقط پس از بررسی این شناسه در سرور و اطمینان از ثبت‌نشدن فروش و نبود پرداخت مشتری تایید کنید. سابقه محفوظ است؛ موجودی دوباره همگام شود.', 'یوازې د دې پېژند د سرور کتنې او د پېرودونکي د پیسو د نه پاتې کېدو وروسته تایید کړئ. سابقه ساتل کېږي؛ زېرمه بیا همغږي کړئ.')}',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(ctx, false),
            child: Text(MaterialLocalizations.of(ctx).cancelButtonLabel),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(ctx, true),
            child: Text(
              medicineText(
                ctx,
                'Verified — cancel test sale',
                'بررسی شد — لغو فروش آزمایشی',
                'تایید شو — ازمایښتي پلور لغوه کړئ',
              ),
            ),
          ),
        ],
      ),
    );
    if (approved != true || !mounted) return;
    try {
      await MobileSyncEngine.exclusiveLocalMaintenance(() async {
        final current = await ref
            .read(mobileRegistrationRepositoryProvider)
            .load();
        if (current == null ||
            current.standalone ||
            current.tenantId != user.tenantId ||
            current.userId != user.userId ||
            current.activationId != user.activationId ||
            !current.permissions.contains('pos.sell')) {
          throw StateError('Registration changed.');
        }
        final db = await ref.read(pharmacyDatabaseProvider.future);
        await MobileSyncRepository(db).cancelRejectedPrescriptionTestSale(
          sale.key,
          user.userId,
          verifiedUnpostedTestSale: true,
        );
      });
      if (mounted) {
        setState(() {
          _error = null;
          _message = medicineText(
            context,
            'Test sale cancelled locally. Sync now to refresh stock.',
            'فروش آزمایشی محلی لغو شد؛ موجودی را همگام کنید.',
            'ازمایښتي پلور ځايي لغوه شو؛ زېرمه همغږي کړئ.',
          );
        });
        await _load();
      }
    } catch (error) {
      reportAppFailure(FailureArea.foregroundSync, error);
      if (mounted) {
        setState(
          () => _error = failureMessage(context, classifyFailure(error)),
        );
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final foregroundError = ref.watch(foregroundSyncFeedbackProvider);
    final AppStrings strings = AppStrings.of(context);
    final AsyncValue<MobileRegistration?> registration = ref.watch(
      mobileRegistrationProvider,
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: registration.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (Object error, StackTrace stackTrace) => AppErrorView(
            failure: classifyFailure(error),
            onRetry: () => ref.invalidate(mobileRegistrationProvider),
          ),
          data: (MobileRegistration? value) {
            if (value == null) {
              return Text(strings.registrationRequired);
            }

            if (_loading) {
              return const Center(child: CircularProgressIndicator());
            }

            final SyncStatusSnapshot status =
                _status ?? const SyncStatusSnapshot(pending: 0, rejected: 0);

            return Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: <Widget>[
                Text(
                  strings.syncStatusTitle,
                  style: Theme.of(context).textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.w800),
                ),
                const SizedBox(height: 8),
                Text(
                  '${strings.syncPending}: ${status.pending} · '
                  '${strings.syncRejected}: ${status.rejected}',
                ),
                const SizedBox(height: 4),
                Text(
                  status.lastSyncedAt == null
                      ? strings.syncNever
                      : '${strings.syncLast}: ${status.lastSyncedAt}',
                  style: Theme.of(context).textTheme.bodySmall,
                ),
                const SizedBox(height: 4),
                Text(
                  strings.serverNotVerified,
                  style: Theme.of(context).textTheme.bodySmall,
                ),
                if (_message != null) ...<Widget>[
                  const SizedBox(height: 12),
                  Text(_message!),
                ],
                if (_error != null || foregroundError != null) ...<Widget>[
                  const SizedBox(height: 12),
                  Text(
                    _error ?? foregroundError!,
                    style: TextStyle(
                      color: Theme.of(context).colorScheme.error,
                    ),
                  ),
                ],
                for (final sale in _rejectedSales)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(
                      medicineText(
                        context,
                        'Rejected sale — needs review',
                        'فروش ردشده — نیاز به بررسی',
                        'رد شوی پلور — کتنې ته اړتیا لري',
                      ),
                    ),
                    subtitle: SelectableText(
                      '${sale.error ?? ""}\n${sale.key}',
                    ),
                    trailing: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        IconButton(
                          tooltip: medicineText(
                            context,
                            'Copy transaction ID',
                            'کپی شناسه معامله',
                            'د معاملې پېژند کاپي کړئ',
                          ),
                          onPressed: () async {
                            await Clipboard.setData(
                              ClipboardData(text: sale.key),
                            );
                          },
                          icon: const Icon(Icons.copy),
                        ),
                        if (sale.error == MobileSyncRepository.prescriptionRejection &&
                            value.permissions.contains('pos.sell'))
                          IconButton(
                            tooltip: medicineText(context, 'Correct & retry', 'اصلاح و تلاش دوباره', 'سمون او بیا هڅه'),
                            onPressed: _syncing || value.standalone || value.branchAuthority != null ? null : () => _correctSale(sale, value),
                            icon: const Icon(Icons.edit_outlined),
                          ),
                        if (sale.error ==
                                MobileSyncRepository.prescriptionRejection &&
                            value.permissions.contains('pos.sell'))
                          IconButton(
                            tooltip: medicineText(
                              context,
                              'Cancel verified test sale',
                              'لغو فروش آزمایشی بررسی‌شده',
                              'تایید شوی ازمایښتي پلور لغوه کړئ',
                            ),
                            onPressed: _syncing
                                ? null
                                : () => _cancelTestSale(sale, value),
                            icon: const Icon(Icons.cancel_outlined),
                          ),
                      ],
                    ),
                  ),
                for (final request in _rejected)
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(request.eventType),
                    subtitle: Text(request.error ?? request.key),
                    trailing: IconButton(
                      tooltip: medicineText(
                        context,
                        "Archive rejected request",
                        "بایگانی درخواست ردشده",
                        "رد شوې غوښتنه زېرمه کړئ",
                      ),
                      onPressed: _syncing
                          ? null
                          : () => _archive(request, value),
                      icon: const Icon(Icons.archive_outlined),
                    ),
                  ),
                if (const bool.fromEnvironment('DARMALTOON_BRANCH_PREVIEW') &&
                    !value.standalone)
                  BranchScopePreview(registration: value),
                const SizedBox(height: 16),
                FilledButton.icon(
                  onPressed: _syncing ? null : _syncNow,
                  icon: const Icon(Icons.sync_rounded),
                  label: Text(_syncing ? strings.syncing : strings.syncNow),
                ),
              ],
            );
          },
        ),
      ),
    );
  }
}
