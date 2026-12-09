import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/online_checkout_recovery.dart';
import 'package:businessos_pharmacy/core/network/online_mobile_client.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';

/// A retained command is not an offline mutation or an automatic retry queue.
class RetainedOnlineCommand {
  const RetainedOnlineCommand(this.intent, this.revision);
  final OnlineCommandIntent intent;
  final String revision;
}

class OnlineCommandRecovery {
  OnlineCommandRecovery(this.store, this.registration);

  static const storageKey = 'darmaltoon.online.command.recovery.v1';
  final SecureStore store;
  final MobileRegistration registration;

  List<String?> get _identity => [
    registration.tenantId,
    registration.userId,
    registration.activationId,
    registration.deviceId,
  ];

  Future<RetainedOnlineCommand?> load() async {
    final raw = await store.read(storageKey);
    if (raw == null) return null;
    final saved = jsonDecode(raw);
    if (saved is! Map<String, dynamic> ||
        saved['v'] != 1 ||
        jsonEncode(saved['identity']) != jsonEncode(_identity) ||
        saved['body'] is! String ||
        (saved['body'] as String).length > 65536 ||
        saved['revision'] is! String ||
        !RegExp(r'^[0-9a-f]{64}$').hasMatch(saved['revision'] as String)) {
      throw const FormatException('Retained command cannot be safely restored.');
    }
    final body = jsonDecode(saved['body'] as String);
    if (body is! Map<String, dynamic>) {
      throw const FormatException('Invalid retained command.');
    }
    final intent = OnlineCommandIntent(body);
    if (intent.body != saved['body']) {
      throw const FormatException('Retained command body changed.');
    }
    return RetainedOnlineCommand(intent, saved['revision'] as String);
  }

  Future<Map<String, dynamic>> submit(
    OnlineMobileClient client,
    OnlineCommandIntent intent,
    String revision,
  ) => NativeSyncLock.run(() async {
    if (await store.read(OnlineCheckoutRecovery.storageKey) != null) {
      throw const FormatException('Resolve the original checkout first.');
    }
    final existing = await load();
    if (existing != null &&
        (existing.intent.body != intent.body ||
            existing.revision != revision)) {
      throw const FormatException('Resolve the previous command first.');
    }
    if (existing == null) {
      if (intent.body.length > 65536 ||
          !RegExp(r'^[0-9a-f]{64}$').hasMatch(revision)) {
        throw const FormatException('Invalid command recovery record.');
      }
      final encoded = jsonEncode({
        'v': 1,
        'identity': _identity,
        'revision': revision,
        'body': intent.body,
      });
      await store.write(storageKey, encoded);
      if (await store.read(storageKey) != encoded) {
        throw const FormatException('Command recovery could not be saved.');
      }
    }
    return client.command(intent, revision);
  }, domain: 'online-checkout');

  Future<Map<String, dynamic>> recover(OnlineMobileClient client) =>
      NativeSyncLock.run(() async {
        final saved = await load();
        if (saved == null) {
          throw const FormatException('No retained command.');
        }
        return client.command(
          saved.intent,
          saved.revision,
          receiptOnly: true,
        );
      }, domain: 'online-checkout');

  Future<void> acknowledge(OnlineMobileClient client, String serverId) =>
      NativeSyncLock.run(() async {
        final receipt = await recover(client);
        if (serverId.isEmpty ||
            receipt['status'] != 'accepted' ||
            receipt['server_id'] != serverId) {
          throw const FormatException('Command remains unconfirmed.');
        }
        await store.delete(storageKey);
      }, domain: 'online-checkout');
}
