import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/features/standalone/data/standalone_license.dart';

/// Verifies a server-issued replacement lease before any local data restore.
/// The old device is considered revoked only when the signed claim says so;
/// this class never creates or extends a license locally.
class StandaloneRecovery {
  const StandaloneRecovery(this.license);
  final StandaloneLicense license;

  Future<MobileRegistration> authorizeReplacement({
    required String signedLease,
    required String newDeviceId,
  }) => license.verify(signedLease, newDeviceId, allowReplacement: true);
}
