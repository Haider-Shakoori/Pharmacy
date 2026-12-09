import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/localization/app_locale.dart';
import 'package:businessos_pharmacy/features/branches/presentation/branch_operations_gate.dart';
import 'package:businessos_pharmacy/features/shell/presentation/app_shell.dart';
import 'package:businessos_pharmacy/features/standalone/presentation/standalone_gate.dart';
import 'package:businessos_pharmacy/features/sync/application/foreground_sync.dart';
import 'package:flutter/material.dart';
import 'package:go_router/go_router.dart';

GoRouter createAppRouter(ValueNotifier<AppLocale> localeNotifier) {
  return GoRouter(
    initialLocation: '/',
    errorBuilder: (context, state) {
      reportAppFailure(
        FailureArea.navigation,
        state.error ?? StateError('Route unavailable'),
      );
      return Scaffold(
        body: SafeArea(
          child: AppErrorView(
            failure: FailureKind.unexpected,
            onRetry: () => context.go('/'),
          ),
        ),
      );
    },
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
