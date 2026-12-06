import 'dart:async';
import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/device/device_identity.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/network/registered_server_policy.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:http/http.dart' as http;

class MobileRegistrationException implements Exception {
  const MobileRegistrationException(this.message, {this.retryable = false});

  final String message;
  final bool retryable;

  @override
  String toString() => message;
}

class MobileRegistrationClient {
  MobileRegistrationClient({
    http.Client? client,
    this.releasedProtocol,
    this.timeout = const Duration(seconds: 10),
  }) : _client = client ?? http.Client();

  final http.Client _client;
  final ReleasedMobileProtocol? releasedProtocol;
  final Duration timeout;

  /// Release the underlying HTTP connection pool after registration.
  void close() => _client.close();

  Future<http.Response> _securePost(
    Uri uri, {
    required Map<String, String> headers,
    required String body,
  }) async {
    if (!RegisteredServerPolicy.trustedOrigin(uri)) {
      throw const MobileRegistrationException(
        'Registration requires a trusted Darmaltoon HTTPS server.',
      );
    }
    final request = http.Request('POST', uri)..followRedirects = false;
    request.headers.addAll(headers);
    request.body = body;
    final response = await http.Response.fromStream(
      await _client.send(request),
    );
    if (response.statusCode >= 300 && response.statusCode < 400) {
      throw const MobileRegistrationException(
        'Registration server redirected the request.',
      );
    }
    return response;
  }

  Future<Map<String, dynamic>> activate({
    required ServerEndpoint endpoint,
    required DeviceIdentity device,
    required String licenseKey,
  }) => _activationRequest(endpoint, '/api/v1/license/activate', {
    'license_key': licenseKey.trim(),
    'device_id': device.installationId,
    'platform': device.platform,
    'device_name': device.deviceName,
    'device_model': device.model,
    'os_version': device.osVersion,
    'app_version': device.appVersion,
    'build_number': device.buildNumber,
  });

  Future<MobileRegistration> loginActivated({
    required ServerEndpoint endpoint,
    required String proof,
    required String email,
    required String password,
  }) async {
    final data = await _activationRequest(
      endpoint,
      '/api/v1/mobile/session/login',
      {'email': email.trim(), 'password': password},
      proof: proof,
    );
    return MobileRegistration.fromApi(data);
  }

  Future<Map<String, dynamic>> _activationRequest(
    ServerEndpoint endpoint,
    String path,
    Map<String, Object?> body, {
    String? proof,
  }) async {
    if (await (releasedProtocol ?? ReleasedMobileProtocol())
        .requiredForInstallation()) {
      throw const MobileRegistrationException(
        'Released mobile enrollment requires the device-proof activation flow.',
      );
    }
    try {
      final response = await _securePost(
        endpoint.uri.resolve(path),
        headers: {
          'Accept': 'application/json',
          'Content-Type': 'application/json',
          if (proof != null) 'Authorization': 'Bearer $proof',
        },
        body: jsonEncode(body),
      ).timeout(timeout);
      final decoded = jsonDecode(response.body);
      final payload = decoded is Map<String, dynamic>
          ? decoded
          : <String, dynamic>{};
      if (response.statusCode >= 200 &&
          response.statusCode < 300 &&
          payload['data'] is Map<String, dynamic>) {
        return payload['data'] as Map<String, dynamic>;
      }
      throw MobileRegistrationException(
        _errorMessage(payload) ??
            (response.statusCode == 404
                ? 'The updated login service is not available on this server. Contact Darmaltoon support.'
                : 'Request failed with status ${response.statusCode}.'),
        retryable: response.statusCode == 429 || response.statusCode >= 500,
      );
    } on MobileRegistrationException {
      rethrow;
    } on TimeoutException {
      throw const MobileRegistrationException(
        'The pharmacy server did not respond in time.',
        retryable: true,
      );
    } on Object {
      throw const MobileRegistrationException(
        'The pharmacy server could not be reached or returned an invalid response.',
        retryable: true,
      );
    }
  }

  Future<MobileRegistration> register({
    required ServerEndpoint endpoint,
    required DeviceIdentity device,
    required String licenseKey,
    required String email,
    required String password,
  }) async {
    final released =
        releasedProtocol ??
        (ReleasedMobileProtocol.enabled ? ReleasedMobileProtocol() : null);
    if (released != null && await released.requiredForInstallation()) {
      try {
        return await released.register(
          _client,
          device,
          licenseKey,
          email,
          password,
          timeout,
        );
      } on ReleasedMobileFailure catch (error) {
        throw MobileRegistrationException(error.toString());
      } on Object {
        throw const MobileRegistrationException(
          'Released mobile enrollment could not be verified.',
        );
      }
    }
    final Uri uri = endpoint.uri.resolve('/api/v1/mobile/register');

    try {
      final http.Response response = await _securePost(
        uri,
        headers: const <String, String>{
          'Accept': 'application/json',
          'Content-Type': 'application/json',
        },
        body: jsonEncode(<String, Object?>{
          'license_key': licenseKey.trim(),
          'device_id': device.installationId,
          'platform': device.platform,
          'device_name': device.deviceName,
          'device_model': device.model,
          'os_version': device.osVersion,
          'app_version': device.appVersion,
          'build_number': device.buildNumber,
          'email': email.trim(),
          'password': password,
        }),
      ).timeout(timeout);

      final Object? decoded = jsonDecode(response.body);
      final Map<String, dynamic> payload = decoded is Map<String, dynamic>
          ? decoded
          : <String, dynamic>{};

      if (response.statusCode >= 200 && response.statusCode < 300) {
        final Object? data = payload['data'];
        if (data is! Map<String, dynamic>) {
          throw const MobileRegistrationException(
            'The server returned an invalid registration response.',
          );
        }

        return MobileRegistration.fromApi(data);
      }

      final String message =
          _errorMessage(payload) ??
          'Registration failed with status ${response.statusCode}.';

      throw MobileRegistrationException(
        message,
        retryable:
            response.statusCode == 404 ||
            response.statusCode == 408 ||
            response.statusCode == 429 ||
            response.statusCode >= 500,
      );
    } on MobileRegistrationException {
      rethrow;
    } on TimeoutException {
      throw const MobileRegistrationException(
        'The pharmacy server did not respond in time.',
        retryable: true,
      );
    } on FormatException {
      throw const MobileRegistrationException(
        'The pharmacy server returned an invalid response.',
        retryable: true,
      );
    } on Object {
      throw const MobileRegistrationException(
        'The pharmacy server could not be reached.',
        retryable: true,
      );
    }
  }

  Future<MobileRegistration> startTrial({
    required ServerEndpoint endpoint,
    required DeviceIdentity device,
    required String pharmacyCode,
    required String email,
    required String password,
  }) async {
    final released =
        releasedProtocol ??
        (ReleasedMobileProtocol.enabled ? ReleasedMobileProtocol() : null);
    if (released != null && await released.requiredForInstallation()) {
      throw const MobileRegistrationException(
        'Use the approved seven-day trial license key to enroll this device.',
      );
    }
    final Uri uri = endpoint.uri.resolve('/api/v1/mobile/trial/register');

    try {
      final http.Response response = await _securePost(
        uri,
        headers: const <String, String>{
          'Accept': 'application/json',
          'Content-Type': 'application/json',
        },
        body: jsonEncode(<String, Object?>{
          'pharmacy_code': pharmacyCode.trim().toLowerCase(),
          'device_id': device.installationId,
          'platform': device.platform,
          'device_name': device.deviceName,
          'device_model': device.model,
          'os_version': device.osVersion,
          'app_version': device.appVersion,
          'build_number': device.buildNumber,
          'email': email.trim(),
          'password': password,
        }),
      ).timeout(timeout);

      final Object? decoded = jsonDecode(response.body);
      final Map<String, dynamic> payload = decoded is Map<String, dynamic>
          ? decoded
          : <String, dynamic>{};

      if (response.statusCode >= 200 && response.statusCode < 300) {
        final Object? data = payload['data'];
        if (data is! Map<String, dynamic>) {
          throw const MobileRegistrationException(
            'The server returned an invalid trial response.',
          );
        }

        return MobileRegistration.fromApi(data);
      }

      final String message =
          _errorMessage(payload) ??
          'Trial activation failed with status ${response.statusCode}.';

      throw MobileRegistrationException(
        message,
        retryable:
            response.statusCode == 408 ||
            response.statusCode == 429 ||
            response.statusCode >= 500,
      );
    } on MobileRegistrationException {
      rethrow;
    } on TimeoutException {
      throw const MobileRegistrationException(
        'The BusinessOS licensing server did not respond in time.',
        retryable: true,
      );
    } on FormatException {
      throw const MobileRegistrationException(
        'The BusinessOS licensing server returned an invalid response.',
        retryable: true,
      );
    } on Object {
      throw const MobileRegistrationException(
        'The BusinessOS licensing server could not be reached.',
        retryable: true,
      );
    }
  }

  String? _errorMessage(Map<String, dynamic> payload) {
    final Object? errors = payload['errors'];
    if (errors is Map) {
      for (final Object? value in errors.values) {
        if (value is List && value.isNotEmpty) {
          return value.first.toString();
        }
      }
    }

    return payload['message']?.toString();
  }
}
