import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/licensing/offline_lease_authorizer.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:businessos_pharmacy/features/branches/presentation/mobile_branch_workspace_page.dart';
import 'package:businessos_pharmacy/features/registration/presentation/connected_login_page.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_credentials.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_ledger.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_license.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_operations.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_activation_page.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_shell.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class StandaloneGate extends ConsumerStatefulWidget {
  const StandaloneGate({
    required this.child,
    required this.localeNotifier,
    super.key,
  });
  final Widget child;
  final ValueNotifier<AppLocale> localeNotifier;
  @override
  ConsumerState<StandaloneGate> createState() => _StandaloneGateState();
}

class _StandaloneGateState extends ConsumerState<StandaloneGate>
    with WidgetsBindingObserver {
  final password = TextEditingController();
  String? unlocked, error;
  bool busy = false;
  @override
  void initState() {
    super.initState();
    WidgetsBinding.instance.addObserver(this);
  }

  @override
  void dispose() {
    WidgetsBinding.instance.removeObserver(this);
    password.dispose();
    super.dispose();
  }

  String t(String en, String fa, String ps) =>
      medicineText(context, en, fa, ps);
  void _lock() {
    if (mounted) {
      setState(() {
        unlocked = null;
        password.clear();
        error = null;
      });
    }
  }

  @override
  void didChangeAppLifecycleState(AppLifecycleState state) {
    if ((state == AppLifecycleState.paused ||
            state == AppLifecycleState.detached) &&
        unlocked != null) {
      Navigator.of(context).popUntil((route) => route.isFirst);
      _lock();
    }
  }

  Future<void> _unlock(MobileRegistration user) async {
    if (busy) return;
    setState(() => busy = true);
    try {
      final store = ref.read(secureStoreProvider);
      final repo = ref.read(mobileRegistrationRepositoryProvider);
      if (await store.read('installation_id') != user.deviceId) {
        throw StateError('This license is bound to a different installation.');
      }
      await const StandaloneLicense().issuedAt(user);
      if (!await StandaloneCredentials(store).unlock(user, password.text)) {
        throw StateError('Incorrect password or temporary retry delay.');
      }
      final db = await ref.read(pharmacyDatabaseProvider.future);
      if (user.leaseExpired) {
        await StandaloneLedger(db)
            .assertAuthority(StandaloneLedger.identity(user));
      } else {
        await StandaloneOperations(
          db,
          user,
          authorize: OfflineLeaseAuthorizer(
            database: db,
            registrationRepository: repo,
            secureStore: store,
          ).assertCanTransact,
        ).initialize();
      }
      final current = await repo.load();
      if (current == null ||
          !current.standalone ||
          current.leaseToken != user.leaseToken) {
        throw StateError('Registration changed.');
      }
      if (mounted) setState(() => unlocked = user.leaseToken);
    } catch (e) {
      if (mounted) setState(() => error = e.toString());
    } finally {
      if (mounted) {
        setState(() {
          busy = false;
          password.clear();
        });
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final state = ref.watch(mobileRegistrationProvider);
    if (state.isLoading && !state.hasValue) {
      return const Scaffold(body: Center(child: CircularProgressIndicator()));
    }
    if (state.hasError && !state.hasValue) {
      return Scaffold(
        body: Center(
          child: FilledButton(
            onPressed: () => ref.invalidate(mobileRegistrationProvider),
            child: Text(t('Retry sign in', 'ورود دوباره', 'بیا ننوتل')),
          ),
        ),
      );
    }
    final user = state.value;
    if (user == null || !user.standalone) {
      return ConnectedLoginGate(
        user: user,
        localeNotifier: widget.localeNotifier,
        child:
            user != null &&
                user.releasedProtocol &&
                (user.branchWorkspaceRequired ||
                    user.branchAuthority != null ||
                    const bool.fromEnvironment('DARMALTOON_BRANCH_WORKSPACE'))
            ? MobileBranchWorkspacePage(
                registration: user,
                localeNotifier: widget.localeNotifier,
              )
            : widget.child,
      );
    }
    if (unlocked == user.leaseToken) {
      return StandaloneShell(
        user: user,
        localeNotifier: widget.localeNotifier,
        onLock: _lock,
      );
    }
    return Scaffold(
      body: SafeArea(
        child: ListView(
          padding: const EdgeInsets.all(24),
          children: [
            const Center(child: DarmaltoonBrandMark()),
            const SizedBox(height: 16),
            Text(
              user.tenantName,
              style: Theme.of(context).textTheme.headlineSmall,
              textAlign: TextAlign.center,
            ),
            Text(user.userName, textAlign: TextAlign.center),
            Text(
              t(
                'Standalone offline • owner login',
                'آفلاین مستقل • ورود مالک',
                'خپلواک افلاین • د مالک ننوتل',
              ),
              textAlign: TextAlign.center,
            ),
            if (user.leaseExpired)
              Text(
                t(
                  'License expired. Renew to post new transactions.',
                  'جواز منقضی شده؛ برای معاملات جدید تمدید کنید.',
                  'جواز ختم شوی؛ د نویو معاملو لپاره یې نوی کړئ.',
                ),
              ),
            const SizedBox(height: 24),
            TextField(
              controller: password,
              obscureText: true,
              autocorrect: false,
              enableSuggestions: false,
              onSubmitted: (_) => _unlock(user),
              decoration: InputDecoration(
                labelText: t(
                  'Local owner password',
                  'رمز محلی مالک',
                  'د ځايي مالک پټنوم',
                ),
              ),
            ),
            if (error != null)
              Text(
                error!,
                style: TextStyle(color: Theme.of(context).colorScheme.error),
              ),
            const SizedBox(height: 12),
            FilledButton(
              onPressed: busy ? null : () => _unlock(user),
              child: Text(t('Unlock', 'باز کردن', 'خلاصول')),
            ),
            OutlinedButton(
              onPressed: busy
                  ? null
                  : () => Navigator.of(context).push(
                      MaterialPageRoute<void>(
                        builder: (_) =>
                            StandaloneActivationPage(renewing: user),
                      ),
                    ),
              child: Text(
                t(
                  'Renew signed license',
                  'تمدید جواز امضاشده',
                  'لاسلیک شوی جواز نوی کړئ',
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
