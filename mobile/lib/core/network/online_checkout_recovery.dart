import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/network/online_mobile_client.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/native_sync_lock.dart';

/// One unresolved intent per installation. Encrypted storage is required.
/// This is a recovery record, not an offline transaction or sync outbox.
class OnlineCheckoutRecovery {
  OnlineCheckoutRecovery(this.store, this.registration);

  final SecureStore store;
  final MobileRegistration registration;
  static const storageKey = 'darmaltoon.online.checkout.recovery.v1';

  List<String?> get _identity => [
    registration.tenantId,
    registration.userId,
    registration.activationId,
    registration.deviceId,
  ];

  Future<OnlineCheckoutIntent?> load() async {
    final raw = await store.read(storageKey);
    if (raw == null) return null;
    final saved = jsonDecode(raw);
    if (saved is! Map<String, dynamic> ||
        saved['v'] != 1 ||
        jsonEncode(saved['identity']) != jsonEncode(_identity) ||
        saved['body'] is! String ||
        (saved['body'] as String).length > 65536) {
      throw const FormatException(
        'Retained checkout belongs to another session or cannot be read.',
      );
    }
    final data = jsonDecode(saved['body'] as String);
    if (data is! Map<String, dynamic>) {
      throw const FormatException('Invalid retained checkout.');
    }
    final intent = OnlineCheckoutIntent(data);
    if (intent.body != saved['body']) {
      throw const FormatException('Retained checkout body changed.');
    }
    return intent;
  }

  Future<Map<String, dynamic>> submit(
    OnlineMobileClient client,
    OnlineCheckoutIntent intent,
    String revision,
  ) => NativeSyncLock.run(() async {
    if (await store.read('darmaltoon.online.command.recovery.v1') != null) {
      throw const FormatException('Resolve the retained online command first.');
    }
    final existing = await load();
    if (existing != null && existing.body != intent.body) {
      throw const FormatException('Resolve the previous checkout first.');
    }
    if (existing == null) {
      final encoded = jsonEncode({
        'v': 1,
        'identity': _identity,
        'body': intent.body,
      });
      if (intent.body.length > 65536) {
        throw const FormatException('Checkout is too large.');
      }
      await store.write(storageKey, encoded);
      if (await store.read(storageKey) != encoded) {
        throw const FormatException('Checkout recovery could not be saved.');
      }
    }
    // Never remove on timeout, cancellation, rejection or malformed response.
    return client.checkout(intent, revision);
  }, domain: 'online-checkout');

  Future<Map<String, dynamic>> recover(
    OnlineMobileClient client,
    String revision,
  ) => NativeSyncLock.run(() async {
    final intent = await load();
    if (intent == null) {
      throw const FormatException('No retained checkout.');
    }
    return client.recover(intent, revision);
  }, domain: 'online-checkout');

  Future<Map<String, dynamic>> cancel(
    OnlineMobileClient client,
    String revision,
  ) => NativeSyncLock.run(() async {
    final intent = await load();
    if (intent == null) {
      throw const FormatException('No retained checkout.');
    }
    return client.cancel(intent, revision);
  }, domain: 'online-checkout');

  Future<void> acknowledgeCancellation(
    OnlineMobileClient client,
    String revision,
  ) => NativeSyncLock.run(() async {
    final intent = await load();
    if (intent == null) {
      throw const FormatException('No retained checkout.');
    }
    final result = await client.recover(intent, revision);
    if (result['status'] != 'cancelled' ||
        result['idempotency_key'] != intent.key) {
      throw const FormatException('Cancellation remains unconfirmed.');
    }
    await store.delete(storageKey);
  }, domain: 'online-checkout');

  /// Called only after explicit receipt acknowledgement. Recheck the server
  /// under the same lock, so a lost response cannot authorize deletion.
  Future<void> acknowledge(
    OnlineMobileClient client,
    String revision,
    String saleId,
  ) => NativeSyncLock.run(() async {
    final intent = await load();
    if (intent == null) {
      throw const FormatException('No retained checkout.');
    }
    final receipt = await client.recover(intent, revision);
    if (receipt['sale_id'] != saleId || saleId.isEmpty) {
      throw const FormatException('Server receipt has not been confirmed.');
    }
    await store.delete(storageKey);
  }, domain: 'online-checkout');
}
