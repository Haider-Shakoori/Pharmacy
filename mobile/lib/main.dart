import 'package:businessos_pharmacy/core/sync/background_sync.dart';
import 'package:businessos_pharmacy/app/app.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

Future<void> main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // Scheduler restrictions must not prevent the pharmacy UI from opening.
  try {
    await BackgroundSync.initialize();
  } on Object {
    // Foreground sync stays available; resume retries scheduling.
  }
  runApp(const ProviderScope(child: BusinessOsPharmacyApp()));
}
