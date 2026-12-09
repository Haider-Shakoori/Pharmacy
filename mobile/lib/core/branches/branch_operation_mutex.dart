import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';

/// Serializes staged POS and transfer changes within the app isolate.
class BranchOperationMutex {
  static bool _busy = false;
  static Future<T> run<T>(Future<T> Function() operation) async {
    if (_busy) {
      throw const MobileSyncException('Another branch operation is running.');
    }
    _busy = true;
    try {
      return await NativeSyncLock.run(operation);
    } finally {
      _busy = false;
    }
  }
}
