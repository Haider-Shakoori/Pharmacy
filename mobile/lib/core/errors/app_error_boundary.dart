import 'dart:async';
import 'dart:ui';

import 'package:businessos_pharmacy/core/errors/app_error_view.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// Defer notifier updates outside build/layout and provider notifications.
void reportAppFailure(FailureArea area, Object error, {bool notify = false}) {
  scheduleMicrotask(() {
    AppFailures.instance.record(area, error, notify: notify);
  });
}

void installAppErrorHandlers() {
  FlutterError.onError = (details) {
    reportAppFailure(FailureArea.framework, details.exception, notify: true);
  };
  PlatformDispatcher.instance.onError = (error, stack) {
    reportAppFailure(FailureArea.asynchronous, error, notify: true);
    return true;
  };
  ErrorWidget.builder = (_) => const SafeRenderFailure();
}

final class AppFailureObserver extends ProviderObserver {
  const AppFailureObserver();

  @override
  void providerDidFail(
    ProviderObserverContext context,
    Object error,
    StackTrace stackTrace,
  ) {
    reportAppFailure(FailureArea.provider, error);
  }
}
