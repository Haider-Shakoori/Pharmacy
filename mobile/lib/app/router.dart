import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/features/branches/presentation/branch_operations_gate.dart';
import 'package:businessos_pharmacy/features/shell/presentation/app_shell.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_gate.dart';
import 'package:businessos_pharmacy/features/sync/application/foreground_sync.dart';
import 'package:flutter/foundation.dart';
import 'package:go_router/go_router.dart';

GoRouter createAppRouter(ValueNotifier<AppLocale> localeNotifier) {
  return GoRouter(
    initialLocation: '/',
    routes: <RouteBase>[
      GoRoute(
        path: '/',
        builder: (context, state) => StandaloneGate(
          localeNotifier: localeNotifier,
          child: BranchOperationsGate(
            child: ForegroundSync(
              child: AppShell(localeNotifier: localeNotifier),
            ),
          ),
        ),
      ),
    ],
  );
}
