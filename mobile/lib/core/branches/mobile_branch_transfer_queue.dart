import 'dart:convert';

import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_session.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:uuid/uuid.dart';

/// A durable single-command journal. An uncertain network result is retried
/// with the identical action key and payload, never a new stock mutation.
class MobileBranchTransferQueue {
  MobileBranchTransferQueue(this.grants, this.session, this.storage);
  final MobileBranchGrantStore grants;
  final MobileBranchSession session;
  final SecureStore storage;
  static bool _busy = false;
  Future<T> _exclusive<T>(Future<T> Function() fn) async {
    if (_busy) throw const MobileSyncException('Transfer command in progress.');
    _busy = true;
    try {
      return await fn();
    } finally {
      _busy = false;
    }
  }

  Future<String> _key() async {
    final g = await grants.authorize();
    return 'pharmacy.branch.transfer.v1.${Uri.encodeComponent(g.scope.tenantId)}.${Uri.encodeComponent(g.scope.userId)}.${Uri.encodeComponent(g.deviceId)}';
  }

  Future<Map<String, dynamic>?> pending() async {
    final raw = await storage.read(await _key());
    if (raw == null) return null;
    final value = jsonDecode(raw);
    if (value is! Map<String, dynamic> ||
        value['v'] != 1 ||
        value['branch'] is! String ||
        value['revision'] is! String ||
        value['activation'] is! String ||
        value['action'] is! String ||
        value['body'] is! Map<String, dynamic>)
      throw const FormatException('Invalid pending transfer command.');
    return value;
  }

  Future<Map<String, dynamic>> submit(
    String branch,
    String action,
    Map<String, Object?> body, {
    String? transferId,
  }) => _exclusive(() async {
    final g = await grants.authorize();
    await g.databaseScope(branch);
    if (await session.selected() != branch)
      throw const MobileSyncException('Select the branch first.');
    if (await pending() != null)
      throw const MobileSyncException(
        'Resolve the original pending transfer before another action.',
      );
    final key = await _key();
    final command = {
      'v': 1,
      'branch': branch,
      'revision': g.scope.revision,
      'activation': g.scope.activationId,
      'action': action,
      'transfer': transferId,
      'body': {...body, 'action_key': const Uuid().v4()},
    };
    await storage.write(key, jsonEncode(command));
    return _send(key, command);
  });
  Future<Map<String, dynamic>> retry() => _exclusive(() async {
    final key = await _key();
    final command = await pending();
    if (command == null)
      throw const MobileSyncException('No pending transfer.');
    return _send(key, command);
  });
  Future<Map<String, dynamic>> _send(
    String key,
    Map<String, dynamic> command,
  ) async {
    final g = await grants.authorize();
    if (command['revision'] != g.scope.revision ||
        command['activation'] != g.scope.activationId ||
        command['branch'] != await session.selected() ||
        key != await _key()) {
      throw const MobileSyncException(
        'Transfer authority changed. Keep the original command for reconciliation.',
      );
    }
    final result = await session.transfer(
      command['branch'] as String,
      command['action'] as String,
      Map<String, Object?>.from(command['body'] as Map),
      transferId: command['transfer'] as String?,
    );
    if (key != await _key())
      throw const MobileSyncException('Transfer identity changed.');
    await storage.delete(key);
    return result;
  }
}
