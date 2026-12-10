import 'package:businessos_pharmacy/app/app.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/sync/background_sync.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();
  installAppErrorHandlers();

  // Scheduler restrictions must not prevent the pharmacy UI from opening.
  try {
    await BackgroundSync.initialize();
  } on Object catch (error) {
    reportAppFailure(FailureArea.startup, error);
    // Foreground sync stays available; resume retries scheduling.
  }
  runApp(
    const ProviderScope(
      observers: [AppFailureObserver()],
      child: BusinessOsPharmacyApp(),
    ),
  );
}
