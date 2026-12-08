import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration_client.dart';
import 'package:businessos_pharmacy/core/device/device_identity_service.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

/// A device activation has no user identity or application permissions.
class ConnectedActivation {
  factory ConnectedActivation.fromApi(
    Map<String, dynamic> data,
    String deviceId,
  ) {
    final tenant = data['tenant'];
    if (tenant is! Map) {
      throw const FormatException('Invalid activation response.');
    }
    String field(Object? value) {
      if (value == null || value.toString().trim().isEmpty) {
        throw const FormatException('Incomplete activation response.');
      }
      return value.toString();
    }

    return ConnectedActivation(
      tenantId: field(tenant['id']),
      tenantName: field(tenant['name']),
      activationId: field(data['activation_id']),
      deviceId: field(deviceId),
      proof: field(data['lease_token']),
    );
  }
  factory ConnectedActivation.fromJson(Map<String, dynamic> data) =>
      ConnectedActivation.fromApi({
        'tenant': {'id': data['tenant_id'], 'name': data['tenant_name']},
        'activation_id': data['activation_id'],
        'lease_token': data['proof'],
      }, data['device_id'] as String);
  const ConnectedActivation({
    required this.tenantId,
    required this.tenantName,
    required this.activationId,
    required this.deviceId,
    required this.proof,
  });
  final String tenantId, tenantName, activationId, deviceId, proof;
  Map<String, dynamic> toJson() => {
    'tenant_id': tenantId,
    'tenant_name': tenantName,
    'activation_id': activationId,
    'device_id': deviceId,
    'proof': proof,
  };
}

class ConnectedActivationRepository {
  const ConnectedActivationRepository(this.store);
  final SecureStore store;
  static const key = 'pharmacy.mobile.activation.v1';
  Future<ConnectedActivation?> load() async {
    final raw = await store.read(key);
    if (raw == null) return null;
    return ConnectedActivation.fromJson(
      jsonDecode(raw) as Map<String, dynamic>,
    );
  }

  Future<void> save(ConnectedActivation activation) =>
      store.write(key, jsonEncode(activation.toJson()));
  Future<void> clear() => store.delete(key);
}

final connectedActivationRepositoryProvider =
    Provider<ConnectedActivationRepository>(
      (ref) => ConnectedActivationRepository(ref.watch(secureStoreProvider)),
    );
typedef ActivateConnectedDevice = Future<ConnectedActivation> Function(
  String license,
);
final activateConnectedDeviceProvider = Provider<ActivateConnectedDevice>((
  ref,
) {
  return (license) async {
    final device = await ref.read(deviceIdentityServiceProvider).load();
    final client = MobileRegistrationClient();
    try {
      final data = await client.activate(
        endpoint: ServerEndpoint.fromInput(
          'https://darmaltoon.com',
          ServerEndpointKind.cloud,
        ),
        device: device,
        licenseKey: license,
      );
      final activation = ConnectedActivation.fromApi(
        data,
        device.installationId,
      );
      await ref.read(connectedActivationRepositoryProvider).save(activation);
      return activation;
    } finally {
      client.close();
    }
  };
});
