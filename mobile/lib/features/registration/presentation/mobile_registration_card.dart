import 'package:businessos_pharmacy/core/auth/connected_activation.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/database_providers.dart';
import 'package:businessos_pharmacy/core/localization/app_strings.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_engine.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/features/medicines/presentation/medicine_ui_strings.dart';
import 'package:flutter/material.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

class MobileRegistrationCard extends ConsumerStatefulWidget {
  const MobileRegistrationCard({super.key});

  @override
  ConsumerState<MobileRegistrationCard> createState() =>
      _MobileRegistrationCardState();
}

class _MobileRegistrationCardState
    extends ConsumerState<MobileRegistrationCard> {
  bool _registering = false;

  Future<void> _unregister() async {
    if (_registering) return;
    if (MobileSyncEngine.isRunning) {
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(
          content: Text('Finish synchronization before unregistering.'),
        ),
      );
      return;
    }
    setState(() => _registering = true);
    try {
      final current = await ref
          .read(mobileRegistrationRepositoryProvider)
          .load();
      final db = await ref.read(pharmacyDatabaseProvider.future);
      final status = await MobileSyncRepository(db).status();
      if (!mounted) return;
      if (status.pending > 0 || status.rejected > 0) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              medicineText(
                context,
                'Resolve pending and rejected transactions before unregistering.',
                'قبل از لغو ثبت، معاملات معلق و ردشده را حل کنید.',
                'له ثبت لغوه کولو مخکې پاتې او رد شوې راکړې ورکړې حل کړئ.',
              ),
            ),
          ),
        );
        return;
      }
      final approved = await showDialog<bool>(
        context: context,
        builder: (dialog) => AlertDialog(
          title: Text(AppStrings.of(dialog).unregisterDevice),
          content: Text(
            medicineText(
              dialog,
              'Unregister this device? You will need valid credentials to reconnect. Local records are not deleted.',
              'ثبت دستگاه لغو شود؟ برای اتصال دوباره به معلومات معتبر نیاز دارید. سوابق محلی حذف نمی‌شوند.',
              'د وسیلې ثبت لغوه شي؟ د بیا نښلولو لپاره معتبر معلومات اړین دي. ځايي سوابق نه حذف کېږي.',
            ),
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialog, false),
              child: Text(MaterialLocalizations.of(dialog).cancelButtonLabel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialog, true),
              child: Text(AppStrings.of(dialog).unregisterDevice),
            ),
          ],
        ),
      );
      if (!mounted || approved != true) return;
      await MobileSyncEngine.exclusiveLocalMaintenance(() async {
        final latest = await ref
            .read(mobileRegistrationRepositoryProvider)
            .load();
        final finalStatus = await MobileSyncRepository(db).status();
        if (!mounted) return;
        if (current == null ||
            latest == null ||
            latest.tenantId != current.tenantId ||
            latest.userId != current.userId ||
            latest.activationId != current.activationId ||
            latest.deviceId != current.deviceId ||
            finalStatus.pending > 0 ||
            finalStatus.rejected > 0) {
          throw StateError(
            'Registration or pending transactions changed. Refresh and retry.',
          );
        }
        await ref.read(connectedActivationRepositoryProvider).clear();
        await ref.read(mobileRegistrationRepositoryProvider).clear();
      });
      if (!mounted) return;
      ref.invalidate(mobileRegistrationProvider);
      ref.invalidate(localDatabaseScopeProvider);
      ref.invalidate(pharmacyDatabaseProvider);
    } catch (error) {
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(error.toString())));
      }
    } finally {
      if (mounted) setState(() => _registering = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final AppStrings strings = AppStrings.of(context);
    final AsyncValue<MobileRegistration?> registration = ref.watch(
      mobileRegistrationProvider,
    );

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(20),
        child: registration.when(
          loading: () => const Center(child: CircularProgressIndicator()),
          error: (Object error, StackTrace stackTrace) =>
              Text(error.toString()),
          data: (MobileRegistration? current) {
            if (current != null) {
              return Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: <Widget>[
                  Text(
                    strings.registeredDevice,
                    style: Theme.of(context).textTheme.titleMedium
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                  const SizedBox(height: 8),
                  Text(current.tenantName),
                  Text('${current.userName} • ${current.userEmail}'),
                  const SizedBox(height: 8),
                  Text(
                    'Access expires: ${current.accessExpiresAt.toLocal()}',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  Text(
                    'Offline lease expires: ${current.leaseExpiresAt.toLocal()}',
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                  if (current.accessExpired ||
                      current.leaseExpired) ...<Widget>[
                    const SizedBox(height: 8),
                    Text(
                      current.leaseExpired
                          ? 'Offline transactions are unavailable until the lease is renewed. Connect to the pharmacy server and synchronize.'
                          : 'The online session has expired. Connect to the pharmacy server and synchronize to renew it.',
                      style: TextStyle(
                        color: Theme.of(context).colorScheme.error,
                      ),
                    ),
                  ],
                  const SizedBox(height: 16),
                  OutlinedButton.icon(
                    onPressed: _registering ? null : _unregister,
                    icon: const Icon(Icons.swap_horiz_rounded),
                    label: Text(strings.unregisterDevice),
                  ),
                ],
              );
            }

            return Text(
              medicineText(
                context,
                'Activate your device from the startup screen.',
                'دستگاه را از صفحه آغاز فعال کنید.',
                'وسیله د پیل له پردې فعاله کړئ.',
              ),
            );
          },
        ),
      ),
    );
  }
}
