import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/config/app_environment.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/theme/app_theme.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/catalog/data/native_stock_transfer_api.dart';
import 'package:businessos_pharmacy/features/catalog/presentation/native_stock_transfer_workspace.dart';
import 'package:businessos_pharmacy/features/finance/data/finance_repository.dart';
import 'package:businessos_pharmacy/features/finance/data/mobile_payment_queue.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/registration/presentation/mobile_registration_card.dart';
import 'package:businessos_pharmacy/features/settings/data/native_shift_api.dart';
import 'package:businessos_pharmacy/features/settings/data/shift_repository.dart';
import 'package:businessos_pharmacy/features/settings/presentation/connection_mode_card.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:url_launcher/url_launcher.dart';
import 'package:uuid/uuid.dart';

String _t(BuildContext c, String en, String fa, String ps) =>
    medicineText(c, en, fa, ps);

Future<void> openSettingsWeb(
  BuildContext context,
  MobileRegistration user,
  String section,
) async {
  final url = financeWebUrl(user.cloudBaseUrl, [section]);
  try {
    if (url != null &&
        await launchUrl(url, mode: LaunchMode.externalApplication)) {
      return;
    }
  } catch (_) {}
  if (context.mounted) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(
        content: Text(
          _t(
            context,
            'Unable to open the registered pharmacy website.',
            'باز کردن وبسایت دواخانه ممکن نشد.',
            'د درملتون وېبپاڼه خلاصه نه شوه.',
          ),
        ),
      ),
    );
  }
}

class DeviceLanguageCard extends StatelessWidget {
  const DeviceLanguageCard({required this.notifier, super.key});
  final ValueNotifier<AppLocale> notifier;
  @override
  Widget build(BuildContext context) => DarmaltoonCard(
    padding: const EdgeInsets.all(12),
    child: ValueListenableBuilder<AppLocale>(
      valueListenable: notifier,
      builder: (context, locale, _) => Wrap(
        alignment: WrapAlignment.spaceBetween,
        crossAxisAlignment: WrapCrossAlignment.center,
        spacing: 8,
        runSpacing: 6,
        children: [
          Text(
            AppStrings.of(context).language,
            style: const TextStyle(fontWeight: FontWeight.w700),
          ),
          Wrap(
            spacing: 6,
            children: [
              for (final l in AppLocale.values)
                ChoiceChip(
                  label: Text(l == AppLocale.english ? 'EN' : l.label),
                  selected: l == locale,
                  onSelected: (_) => notifier.value = l,
                ),
            ],
          ),
        ],
      ),
    ),
  );
}

class UserShiftCard extends ConsumerWidget {
  const UserShiftCard({required this.user, super.key});
  final MobileRegistration user;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final allowed = user.permissions.any(
      (p) => [
        'pos.sell',
        'daily_closing.perform',
        'daily_closing.approve',
      ].contains(p),
    );
    final parts = user.userName
        .trim()
        .split(RegExp(r'\s+'))
        .where((s) => s.isNotEmpty)
        .take(2);
    final initials = parts
        .map((s) => String.fromCharCode(s.runes.first))
        .join()
        .toUpperCase();
    return DarmaltoonCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              CircleAvatar(
                backgroundColor: AppColors.primaryContainer,
                foregroundColor: AppColors.primary,
                child: Text(initials.isEmpty ? 'D' : initials),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      user.userName,
                      style: Theme.of(context).textTheme.titleMedium
                          ?.copyWith(fontWeight: FontWeight.w800),
                    ),
                    Text(user.tenantName),
                  ],
                ),
              ),
            ],
          ),
          if (allowed)
            ref
                .watch(pharmacyDatabaseProvider)
                .when(
                  loading: () => const LinearProgressIndicator(),
                  error: (_, _) => Text(
                    _t(
                      context,
                      'Shift status unavailable',
                      'وضعیت شیفت در دسترس نیست',
                      'د نوبت حالت نشته',
                    ),
                  ),
                  data: (db) => _ShiftDetails(
                    key: ValueKey((db, user.userId)),
                    repository: ShiftRepository(db),
                    user: user,
                  ),
                ),
        ],
      ),
    );
  }
}

class _ShiftDetails extends ConsumerStatefulWidget {
  const _ShiftDetails({
    required this.repository,
    required this.user,
    super.key,
  });
  final ShiftRepository repository;
  final MobileRegistration user;
  @override
  ConsumerState<_ShiftDetails> createState() => _ShiftDetailsState();
}

class _ShiftDetailsState extends ConsumerState<_ShiftDetails> {
  late Future<ShiftSummary> _future;
  bool _posting = false;
  bool _needsSync = false;
  DateTime? _postedAt;
  @override
  void initState() {
    super.initState();
    _load();
  }

  void _load() {
    _future = widget.repository.forUser(widget.user.userId);
  }

  Future<void> _postShift(OpenShift? shift, {bool finalize = false}) async {
    if (_posting || _needsSync || MobileSyncEngine.isRunning) return;
    setState(() => _posting = true);
    final client = http.Client();
    try {
      final repo = ref.read(mobileRegistrationRepositoryProvider);
      final db = widget.repository.db;
      final status = await MobileSyncRepository(db).status();
      if (status.pending > 0 || status.rejected > 0) {
        throw StateError(
          'Resolve pending and rejected transactions before changing shifts.',
        );
      }
      final locations = shift == null
          ? await MobilePaymentQueue(db).locations()
          : <String, String>{};
      String? location;
      var cash = '0', notes = '';
      if (!mounted) return;
      final approved = await showDialog<bool>(
        context: context,
        builder: (dialog) => StatefulBuilder(
          builder: (dialog, update) => AlertDialog(
            title: Text(
              finalize
                  ? _t(
                      context,
                      "Finalize business day",
                      "نهایی کردن روز کاری",
                      "کاري ورځ وروستۍ کړئ",
                    )
                  : shift == null
                  ? _t(
                      context,
                      'Open shift online',
                      'باز کردن شیفت آنلاین',
                      'نوبت آنلاین خلاص کړئ',
                    )
                  : _t(
                      context,
                      'Close shift online',
                      'بستن شیفت آنلاین',
                      'نوبت آنلاین وتړئ',
                    ),
            ),
            content: SingleChildScrollView(
              child: Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    _t(
                      context,
                      'Confirm all devices have synchronized before submitting cash counts.',
                      'قبل از ثبت شمارش نقد، همگام‌سازی همه دستگاه‌ها را تأیید کنید.',
                      'د نغدو شمېر له ثبت مخکې د ټولو وسیلو همغږي تایید کړئ.',
                    ),
                  ),
                  if (shift == null)
                    DropdownButtonFormField<String>(
                      initialValue: location,
                      isExpanded: true,
                      items: [
                        for (final e in locations.entries)
                          DropdownMenuItem(
                            value: e.key,
                            child: Text(
                              e.value,
                              overflow: TextOverflow.ellipsis,
                            ),
                          ),
                      ],
                      onChanged: (v) => update(() => location = v),
                      decoration: InputDecoration(
                        labelText: _t(
                          context,
                          'Stock location',
                          'محل ذخیره',
                          'د زېرمې ځای',
                        ),
                      ),
                    )
                  else
                    Text('${shift.location} · ${shift.businessDate}'),
                  TextFormField(
                    initialValue: '0',
                    keyboardType: const TextInputType.numberWithOptions(
                      decimal: true,
                    ),
                    onChanged: (v) => cash = v,
                    decoration: InputDecoration(
                      labelText: shift == null && !finalize
                          ? _t(
                              context,
                              'Opening cash (AFN)',
                              'نقد آغاز (AFN)',
                              'د پیل نغدي (AFN)',
                            )
                          : _t(
                              context,
                              'Counted cash (AFN)',
                              'نقد شمارش‌شده (AFN)',
                              'شمېرل شوې نغدي (AFN)',
                            ),
                    ),
                  ),
                  if (shift != null || finalize)
                    TextFormField(
                      maxLength: 1000,
                      onChanged: (v) => notes = v,
                      decoration: InputDecoration(
                        labelText: _t(context, 'Notes', 'یادداشت', 'یادښت'),
                      ),
                    ),
                ],
              ),
            ),
            actions: [
              TextButton(
                onPressed: () => Navigator.pop(dialog, false),
                child: Text(MaterialLocalizations.of(dialog).cancelButtonLabel),
              ),
              FilledButton(
                onPressed: shift == null && location == null
                    ? null
                    : () => Navigator.pop(dialog, true),
                child: Text(_t(context, 'Confirm', 'تایید', 'تایید')),
              ),
            ],
          ),
        ),
      );
      if (approved != true || !mounted) return;
      final current = await repo.load();
      final fresh = await MobileSyncRepository(db).status();
      if (current == null ||
          current.tenantId != widget.user.tenantId ||
          current.userId != widget.user.userId ||
          current.activationId != widget.user.activationId ||
          fresh.pending > 0 ||
          fresh.rejected > 0 ||
          MobileSyncEngine.isRunning) {
        throw StateError('Registration or synchronization state changed.');
      }
      setState(() {
        _needsSync = true;
        _postedAt = DateTime.now();
      });
      await NativeShiftApi(HttpMobileSyncTransport(client)).post(
        user: current,
        key: const Uuid().v4(),
        cash: cash,
        location: location,
        shiftId: shift?.id,
        notes: notes,
        finalize: finalize,
      );
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              _t(
                context,
                'Shift operation accepted. Synchronize to refresh.',
                'عملیات شیفت تایید شد؛ همگام کنید.',
                'د نوبت کار تایید شو؛ همغږي وکړئ.',
              ),
            ),
          ),
        );
      }
    } catch (error) {
      reportAppFailure(FailureArea.settings, error);
      if (mounted) {
        ScaffoldMessenger.maybeOf(context)?.showSnackBar(
          SnackBar(
            content: Text(failureMessage(context, classifyFailure(error))),
          ),
        );
      }
    } finally {
      client.close();
      if (mounted) setState(() => _posting = false);
    }
  }

  @override
  Widget build(BuildContext context) => FutureBuilder<ShiftSummary>(
    future: _future,
    builder: (context, s) {
      if (s.connectionState != ConnectionState.done) {
        return const LinearProgressIndicator();
      }
      if (s.hasError) {
        return Text(
          _t(
            context,
            'Shift status unavailable',
            'وضعیت شیفت در دسترس نیست',
            'د نوبت حالت نشته',
          ),
        );
      }
      final data = s.data!;
      final syncRequired =
          _needsSync &&
          (_postedAt == null ||
              data.asOf == null ||
              !data.asOf!.isAfter(_postedAt!));
      if (!syncRequired) _needsSync = false;
      final canClose =
          widget.user.permissions.contains('daily_closing.perform') &&
          financeWebUrl(widget.user.cloudBaseUrl, ['daily-closing']) != null;
      return Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Divider(),
          Wrap(
            alignment: WrapAlignment.spaceBetween,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              Text(
                !data.complete
                    ? _t(
                        context,
                        'Shift status not fully synchronized',
                        'وضعیت شیفت کامل همگام نشده',
                        'د نوبت حالت بشپړ همغږی نه دی',
                      )
                    : data.open.isEmpty
                    ? _t(
                        context,
                        'No cached open shift',
                        'شیفت باز در حافظه نیست',
                        'په ځايي زېرمه کې خلاص نوبت نشته',
                      )
                    : _t(
                        context,
                        'Cached open shift',
                        'شیفت باز محلی',
                        'ځايي خلاص نوبت',
                      ),
              ),
              IconButton(
                tooltip: _t(
                  context,
                  'Refresh shift',
                  'تازه کردن شیفت',
                  'نوبت تازه کړئ',
                ),
                onPressed: () => setState(_load),
                icon: const Icon(Icons.refresh),
              ),
            ],
          ),
          for (final shift in data.open)
            Text(
              '${shift.location} · ${shift.businessDate}${shift.openedAt == null ? '' : ' · ${TimeOfDay.fromDateTime(shift.openedAt!).format(context)}'}',
            ),
          if (data.asOf != null)
            Text(
              '${_t(context, 'Cached as of', 'محلی تا', 'ځايي تر')}: ${MaterialLocalizations.of(context).formatShortDate(data.asOf!)} ${TimeOfDay.fromDateTime(data.asOf!).format(context)}',
              style: Theme.of(context).textTheme.bodySmall,
            ),
          if (widget.user.cashierShiftsEnabled == false)
            Text(
              _t(
                context,
                'Shift management is disabled in pharmacy settings.',
                'مدیریت شیفت در تنظیمات دواخانه غیرفعال است.',
                'د درملتون په تنظیماتو کې د شیفت مدیریت بند دی.',
              ),
            ),
          if (canClose &&
              widget.user.supportsNativeShifts &&
              data.complete) ...[
            if (syncRequired)
              Text(
                _t(
                  context,
                  "Synchronize before another shift operation.",
                  "قبل از عملیات شیفت دیگر همگام کنید.",
                  "له بل نوبت کار مخکې همغږي وکړئ.",
                ),
              ),
            if (data.open.isEmpty && widget.user.cashierShiftsEnabled != false)
              FilledButton(
                onPressed: _posting || syncRequired
                    ? null
                    : () => _postShift(null),
                child: Text(
                  _t(
                    context,
                    "Open shift online",
                    "باز کردن شیفت آنلاین",
                    "نوبت آنلاین خلاص کړئ",
                  ),
                ),
              ),
            for (final shift in data.open)
              FilledButton(
                onPressed: _posting || syncRequired
                    ? null
                    : () => _postShift(shift),
                child: Text(
                  _t(
                    context,
                    "Close shift online",
                    "بستن شیفت آنلاین",
                    "نوبت آنلاین وتړئ",
                  ),
                ),
              ),
          ],
          if (canClose &&
              widget.user.cashierShiftsEnabled != false &&
              widget.user.supportsDailyClosing &&
              data.complete)
            FilledButton(
              onPressed: _posting || syncRequired || data.open.isNotEmpty
                  ? null
                  : () => _postShift(null, finalize: true),
              child: Text(
                _t(
                  context,
                  'Finalize location business day online',
                  'نهایی کردن روز کاری محل آنلاین',
                  'د ځای کاري ورځ آنلاین وروستۍ کړئ',
                ),
              ),
            ),
          if (canClose)
            OutlinedButton.icon(
              onPressed: () =>
                  openSettingsWeb(context, widget.user, 'daily-closing'),
              icon: const Icon(Icons.open_in_new),
              label: Text(
                data.complete && data.open.isNotEmpty
                    ? _t(
                        context,
                        'Close shift on web',
                        'بستن شیفت در وب',
                        'نوبت په وېب کې وتړئ',
                      )
                    : _t(
                        context,
                        'Manage shifts on web',
                        'مدیریت شیفت در وب',
                        'نوبتونه په وېب کې اداره کړئ',
                      ),
              ),
            ),
        ],
      );
    },
  );
}

class DeviceSettingsWorkspace extends ConsumerWidget {
  const DeviceSettingsWorkspace({required this.notifier, super.key});
  final ValueNotifier<AppLocale> notifier;
  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final registration = ref.watch(mobileRegistrationProvider);
    return registration.when(
      loading: () => const LinearProgressIndicator(),
      error: (_, _) => Text(AppStrings.of(context).registrationRequired),
      data: (user) {
        final canConfigure =
            user == null ||
            user.permissions.any(
              (p) => ['settings.manage', 'sync.manage'].contains(p),
            );
        final canSettings =
            user?.permissions.contains('settings.manage') ?? false;
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            DeviceLanguageCard(notifier: notifier),
            const SizedBox(height: 8),
            const MobileRegistrationCard(),
            if (user != null)
              DarmaltoonCard(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    if (user.subscriptionExpiresAt != null) ...[
                      Text(
                        _t(
                          context,
                          'Subscription expiration',
                          'انقضای اشتراک',
                          'د ګډون پای نېټه',
                        ),
                        style: Theme.of(context).textTheme.titleMedium,
                      ),
                      Text(
                        MaterialLocalizations.of(
                          context,
                        ).formatFullDate(user.subscriptionExpiresAt!.toLocal()),
                      ),
                      if (user.subscriptionStatus != null)
                        Text(user.subscriptionStatus!),
                      const Divider(),
                    ],
                    Text(
                      _t(
                        context,
                        'Offline access lease',
                        'مجوز دسترسی آفلاین',
                        'د افلاین لاسرسي جواز',
                      ),
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                    Text(
                      user.leaseExpired
                          ? _t(
                              context,
                              'Expired — synchronize to renew',
                              'منقضی — برای تمدید همگام کنید',
                              'پای ته رسېدلی — د نوي کولو لپاره همغږي کړئ',
                            )
                          : _t(
                              context,
                              'Lease expiry recorded on this device',
                              'تاریخ انقضای مجوز در دستگاه ثبت شده',
                              'د جواز پای نېټه په وسیله کې ثبت ده',
                            ),
                    ),
                    Text(
                      MaterialLocalizations.of(context)
                          .formatFullDate(user.leaseExpiresAt.toLocal()),
                    ),
                    Text(
                      _t(
                        context,
                        'This is the offline access lease, not your annual subscription expiry.',
                        'این مجوز دسترسی آفلاین است، نه تاریخ انقضای اشتراک سالانه.',
                        'دا د افلاین لاسرسي جواز دی، نه د کلني ګډون پای نېټه.',
                      ),
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                    Text(
                      '${_t(context, 'Low-stock threshold', 'حد کمبود موجودی', 'د کمې زېرمې حد')}: ${user.lowStockThreshold}',
                    ),
                    Text(
                      '${_t(context, 'Near-expiry days', 'روزهای نزدیک انقضا', 'د پای نږدې ورځې')}: ${user.nearExpiryDays}',
                    ),
                    if (canSettings &&
                        financeWebUrl(user.cloudBaseUrl, ['settings']) != null)
                      OutlinedButton.icon(
                        onPressed: () =>
                            openSettingsWeb(context, user, 'settings'),
                        icon: const Icon(Icons.open_in_new),
                        label: Text(
                          _t(
                            context,
                            'Pharmacy settings on web',
                            'تنظیمات دواخانه در وب',
                            'د درملتون وېب امستنې',
                          ),
                        ),
                      ),
                  ],
                ),
              ),
            if (canConfigure)
              ConnectionModeCard(
                key: ValueKey(user?.tenantId),
                defaultCloudUri:
                    Uri.tryParse(user?.cloudBaseUrl ?? '')?.hasAuthority == true
                    ? Uri.parse(user!.cloudBaseUrl!)
                    : AppEnvironment.current.apiBaseUri,
                secureStore: ref.watch(secureStoreProvider),
                registeredCloudUrl: user?.cloudBaseUrl,
                registration: user,
                registered: user != null,
              )
            else
              Text(
                _t(
                  context,
                  'Only authorized staff can edit server connections.',
                  'فقط کارمندان مجاز می‌توانند اتصال سرور را تغییر دهند.',
                  'یوازې مجاز کارکوونکي د سرور اړیکه بدلولی شي.',
                ),
              ),
          ],
        );
      },
    );
  }
}

class TransfersWorkspace extends StatelessWidget {
  const TransfersWorkspace({required this.user, super.key});
  final MobileRegistration? user;
  @override
  Widget build(BuildContext context) {
    final u = user;
    return DarmaltoonCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _t(context, 'Stock transfers', 'انتقال موجودی', 'د زېرمې لېږد'),
            style: Theme.of(context).textTheme.titleMedium,
          ),
          if (u != null && NativeStockTransferApi.permitted(u))
            NativeStockTransferWorkspace(user: u)
          else
            Text(
              _t(
                context,
                'Stock transfer capability or permission is unavailable.',
                'قابلیت یا اجازه انتقال موجودی در دسترس نیست.',
                'د زېرمې لېږد وړتیا یا اجازه نشته.',
              ),
            ),
          if (u != null &&
              u.permissions.contains('safe.view') &&
              u.permissions.contains('safe.transfer_pos') &&
              financeWebUrl(u.cloudBaseUrl, ['safe']) != null) ...[
            const Divider(),
            Text(
              _t(
                context,
                'Separate cash-safe workflow',
                'روند جداگانه صندوق نقد',
                'د نغدي صندوق جلا بهیر',
              ),
            ),
            OutlinedButton.icon(
              onPressed: () => openSettingsWeb(context, u, 'safe'),
              icon: const Icon(Icons.open_in_new),
              label: Text(
                _t(
                  context,
                  'POS cash transfer on web',
                  'انتقال نقد فروش در وب',
                  'د پلور نغدي لېږد په وېب کې',
                ),
              ),
            ),
          ],
        ],
      ),
    );
  }
}
