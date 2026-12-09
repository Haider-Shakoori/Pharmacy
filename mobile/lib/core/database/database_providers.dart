import 'dart:async';

import 'package:businessos_pharmacy/core/auth/mobile_registration_providers.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/errors/app_error_boundary.dart';
import 'package:businessos_pharmacy/core/errors/app_failures.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

final FutureProvider<LocalDatabaseScope> localDatabaseScopeProvider =
    FutureProvider<LocalDatabaseScope>((Ref ref) async {
      final store = ref.watch(secureStoreProvider);
      final registration = await ref.watch(mobileRegistrationProvider.future);
      if (registration != null &&
          await ReleasedMobileProtocol(store: store)
              .isOnlineOnlyCredential(registration)) {
        throw StateError('Online-only mode has no operational local database.');
      }
      final identity = await ref.watch(
        mobileRegistrationProvider.selectAsync(
          (registration) => registration == null
              ? null
              : (
                  registration.tenantId,
                  registration.standalone,
                  registration.standalone ? registration.deviceId : null,
                  registration.standalone ? registration.userId : null,
                ),
        ),
      );

      if (identity == null) {
        return LocalDatabaseScope.unbound;
      }

      return identity.$2
          ? LocalDatabaseScope.forStandalone(
              identity.$1,
              identity.$3!,
              identity.$4!,
            )
          : LocalDatabaseScope.forTenant(identity.$1);
    });

final FutureProvider<PharmacyDatabase> pharmacyDatabaseProvider =
    FutureProvider<PharmacyDatabase>((Ref ref) async {
      final LocalDatabaseScope scope = await ref.watch(
        localDatabaseScopeProvider.future,
      );
      final PharmacyDatabase database = PharmacyDatabase.forScope(scope);

      ref.onDispose(() {
        unawaited(
          database.close().catchError((Object error) {
            reportAppFailure(FailureArea.database, error);
          }),
        );
      });

      return database;
    });
