import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/network/connectivity_monitor.dart';
import 'package:businessos_pharmacy/core/theme/darmaltoon_widgets.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// One-line network status. Server reachability is shown on the Sync screen,
/// because a working Wi-Fi link does not prove the pharmacy server is reachable.
class ConnectivityBanner extends ConsumerWidget {
  const ConnectivityBanner({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final AppStrings strings = AppStrings.of(context);
    final ConnectivityMonitor monitor = ref.watch(connectivityMonitorProvider);

    return StreamBuilder<NetworkLinkState>(
      stream: monitor.watch(),
      initialData: NetworkLinkState.unknown,
      builder:
          (BuildContext context, AsyncSnapshot<NetworkLinkState> snapshot) {
            final NetworkLinkState state =
                snapshot.data ?? NetworkLinkState.unknown;
            final IconData icon = switch (state) {
              NetworkLinkState.connected => Icons.wifi_rounded,
              NetworkLinkState.offline => Icons.wifi_off_rounded,
              NetworkLinkState.unknown => Icons.sync_rounded,
            };
            final String label = switch (state) {
              NetworkLinkState.connected => strings.networkAvailable,
              NetworkLinkState.offline => strings.networkUnavailable,
              NetworkLinkState.unknown => strings.networkUnknown,
            };

            return DarmaltoonStatus(
              label: label,
              icon: icon,
              tone: switch (state) {
                NetworkLinkState.connected => DarmaltoonStatusTone.success,
                NetworkLinkState.offline => DarmaltoonStatusTone.warning,
                NetworkLinkState.unknown => DarmaltoonStatusTone.neutral,
              },
            );
          },
    );
  }
}
