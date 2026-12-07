import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/device/device_identity.dart';
import 'package:businessos_pharmacy/core/network/server_endpoint.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:http/http.dart' as http;
import 'package:flutter/services.dart';

/// Development-only opt-in. Native P-256 key providers prefer hardware-backed
/// storage where available; previously enrolled software keys are never silently replaced.
class ReleasedMobileProtocol {
  ReleasedMobileProtocol({
    SecureStore? store,
    String? publicKey,
    String? platform,
    bool useNativeKey = true,
  }) : store = store ?? EncryptedSecureStore(),
       publicKey =
           publicKey ??
           const String.fromEnvironment('DARMALTOON_LICENSE_PUBLIC_KEY'),
       platform = platform ?? Platform.operatingSystem,
       useNativeKey = useNativeKey;

  static const enabled = bool.fromEnvironment('DARMALTOON_RELEASED_MOBILE');
  static final endpoint = ServerEndpoint.fromInput(
    'https://darmaltoon.com',
    ServerEndpointKind.cloud,
  );
  static const marker = 'darmaltoon.released-mobile.enrolled.v2';
  final SecureStore store;
  final String publicKey;
  final String platform;
  final bool useNativeKey;
  final Ed25519 _algorithm = Ed25519();

  Future<bool> requiredForInstallation() async =>
      enabled || await store.read(marker) != null;
  String _denialKey(MobileRegistration value) =>
      'darmaltoon.released-mobile.denied.' +
      value.tenantId +
      '.' +
      value.activationId;
  Future<void> markDenied(MobileRegistration value) =>
      store.write(_denialKey(value), '1');

  Future<_ProofKey> _key(String device, {required bool create}) async {
    if (!['android', 'ios'].contains(platform) ||
        await store.read('installation_id') != device) {
      throw const FormatException(
        'The installed mobile identity is unavailable.',
      );
    }
    final name = 'darmaltoon.released-mobile.key.v2.' + device;
    String? saved = await store.read(name);
    if (saved == null && useNativeKey) {
      return _NativeProofKey.open(
        device,
        create: create && await store.read(marker) == null,
      );
    }
    if (saved == null) {
      if (!create || await store.read(marker) != null) {
        throw const FormatException('The enrolled device key is missing.');
      }
      final random = Random.secure();
      saved = base64Encode(List<int>.generate(32, (_) => random.nextInt(256)));
      await store.write(name, saved);
      if (await store.read(name) != saved)
        throw const FormatException('Device key could not be saved.');
    }
    final seed = base64Decode(saved);
    if (seed.length != 32) throw const FormatException('Invalid device key.');
    try {
      return _SoftwareProofKey(await _algorithm.newKeyPairFromSeed(seed));
    } finally {
      seed.fillRange(0, seed.length, 0);
    }
  }

  static String _hex(List<int> bytes) =>
      bytes.map((x) => x.toRadixString(16).padLeft(2, '0')).join();

  Future<String> _fingerprint(_ProofKey key) async => _hex(
    (await Sha256().hash([
      ...utf8.encode(key.algorithm),
      0,
      ...await key.fingerprintMaterial(),
    ])).bytes,
  );

  Future<Map<String, dynamic>> _signed(String token, String purpose) async {
    final parts = token.split('.');
    final pinned = base64Decode(publicKey);
    if (pinned.length != 32 ||
        token.length > 8192 ||
        parts.length != 3 ||
        parts[0] != 'v1') {
      throw const FormatException(
        'A trusted Darmaltoon signing key is required.',
      );
    }
    final bytes = base64Url.decode(base64Url.normalize(parts[1]));
    final sig = base64Url.decode(base64Url.normalize(parts[2]));
    if (sig.length != 64 ||
        !await _algorithm.verify(
          bytes,
          signature: Signature(
            sig,
            publicKey: SimplePublicKey(pinned, type: KeyPairType.ed25519),
          ),
        )) {
      throw const FormatException('Invalid signed response.');
    }
    final raw = jsonDecode(utf8.decode(bytes));
    if (raw is! Map<String, dynamic> ||
        raw['v'] != 1 ||
        raw['purpose'] != purpose ||
        raw['issued_at'] is! int ||
        raw['expires_at'] is! int ||
        (raw['issued_at'] as int) <= 0 ||
        (raw['expires_at'] as int) <= (raw['issued_at'] as int)) {
      throw const FormatException('Invalid signed contract.');
    }
    return raw;
  }

  int get _now => DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

  Future<String> _prove(
    Map<String, dynamic> response,
    _ProofKey key,
    String device,
    String purpose,
    String intent, {
    MobileRegistration? current,
    String? migrationDigest,
  }) async {
    final envelope = await _signed(
      response['challenge_token'] as String,
      purpose,
    );
    final payload = response['signing_payload'] as String;
    final challenge = jsonDecode(payload);
    String? expectedRequestDigest;
    if (migrationDigest != null) {
      expectedRequestDigest = migrationDigest;
    } else if (current != null) {
      final digest = await Sha256().hash(
        utf8.encode('darmaltoon.mobile-refresh.v1\u0000${current.accessToken}'),
      );
      expectedRequestDigest = digest.bytes
          .map((byte) => byte.toRadixString(16).padLeft(2, '0'))
          .join();
    }
    if (challenge is! Map<String, dynamic> ||
        jsonEncode(envelope['challenge']) != jsonEncode(challenge) ||
        challenge['domain'] != 'darmaltoon.device-proof' ||
        challenge['intent'] != intent ||
        challenge['device_id'] != device ||
        challenge['platform'] != platform ||
        (migrationDigest != null && challenge['request_digest'] != migrationDigest) ||
        (challenge['request_digest'] != null &&
            challenge['request_digest'] != expectedRequestDigest) ||
        challenge['key_algorithm'] != key.algorithm ||
        challenge['key_fingerprint'] != await _fingerprint(key) ||
        challenge['issued_at'] != envelope['issued_at'] ||
        challenge['expires_at'] != envelope['expires_at'] ||
        (envelope['issued_at'] as int) > _now + 60 ||
        (envelope['expires_at'] as int) <= _now ||
        (envelope['expires_at'] as int) - (envelope['issued_at'] as int) >
            180 ||
        (current != null &&
            (challenge['tenant_id'] != current.tenantId ||
                challenge['activation_id'] != current.activationId ||
                envelope['user_id'].toString() != current.userId))) {
      throw const FormatException(
        'The signed device challenge does not match.',
      );
    }
    return key.sign(payload);
  }

  static bool isAuthority(Uri uri) =>
      uri.scheme == 'https' &&
      uri.host == 'darmaltoon.com' &&
      uri.port == 443 &&
      uri.userInfo.isEmpty;

  static Future<http.Response> send(
    http.Client client,
    String method,
    Uri uri,
    Map<String, String> headers,
    String? body,
    Duration timeout,
  ) async {
    if (!isAuthority(uri))
      throw const FormatException(
        'Released credentials require Darmaltoon HTTPS.',
      );
    final request = http.Request(method, uri)..followRedirects = false;
    request.headers.addAll(headers);
    if (body != null) request.body = body;
    return http.Response.fromStream(await client.send(request).timeout(timeout))
        .timeout(timeout);
  }

  Future<Map<String, dynamic>> _post(
    http.Client client,
    String path,
    Map<String, Object?> body, {
    String? token,
    required Duration timeout,
  }) async {
    final response = await send(
      client,
      'POST',
      endpoint.uri.resolve(path),
      {
        'Accept': 'application/json',
        'Content-Type': 'application/json',
        if (token != null) 'Authorization': 'Bearer ' + token,
      },
      jsonEncode(body),
      timeout,
    );
    if (response.statusCode != 200)
      throw ReleasedMobileFailure(response.statusCode);
    final raw = jsonDecode(response.body);
    if (raw is! Map<String, dynamic> || raw['data'] is! Map<String, dynamic>) {
      throw const FormatException('Invalid released mobile response.');
    }
    return raw['data'] as Map<String, dynamic>;
  }

  Future<MobileRegistration> register(
    http.Client client,
    DeviceIdentity device,
    String license,
    String email,
    String password,
    Duration timeout,
  ) async {
    if (device.platform != platform || base64Decode(publicKey).length != 32) {
      throw const FormatException(
        'Build-pinned signing authority is required.',
      );
    }
    final key = await _key(device.installationId, create: true);
    final input = <String, Object?>{
      'license_key': license.trim(),
      'platform': platform,
      'device_id': device.installationId,
      'key_algorithm': key.algorithm,
      'public_key': await key.publicMaterial(),
      'email': email.trim(),
      'password': password,
    };
    // Store the marker before transmitting proof, including lost-response cases.
    await store.write(marker, '1');
    final challenge = await _post(
      client,
      '/api/v2/mobile/activation/challenge',
      input,
      timeout: timeout,
    );
    final proof = await _prove(
      challenge,
      key,
      device.installationId,
      'released_mobile_register_challenge',
      'register_device_key',
    );
    final result = MobileRegistration.fromApi(
      await _post(client, '/api/v2/mobile/activation/complete', {
        ...input,
        'challenge_token': challenge['challenge_token'],
        'signature': proof,
      }, timeout: timeout),
    );
    await verifyRegistration(result, requireOffline: false, liveAccess: true);
    await store.delete(_denialKey(result));
    return result;
  }

  Future<Map<String, dynamic>> reviewMigration(
    http.Client client,
    MobileRegistration current,
    String manifest,
  ) async {
    await verifyRegistration(current, requireOffline: false, liveAccess: true);
    if (!RegExp(r'^[0-9a-f]{64}
    http.Client client,
    MobileRegistration current,
    Duration timeout,
  ) async {
    final device = current.deviceId ?? '';
    try {
      final key = await _key(device, create: false);
      final body = <String, Object?>{'device_id': device};
      final challenge = await _post(
        client,
        '/api/v2/mobile/activation/refresh/challenge',
        body,
        token: current.accessToken,
        timeout: timeout,
      );
      final proof = await _prove(
        challenge,
        key,
        device,
        'released_mobile_refresh_challenge',
        'refresh_entitlement',
        current: current,
      );
      final result = current.withRefreshedSession(
        await _post(
          client,
          '/api/v2/mobile/activation/refresh/complete',
          {
            ...body,
            'challenge_token': challenge['challenge_token'],
            'signature': proof,
          },
          token: current.accessToken,
          timeout: timeout,
        ),
      );
      await verifyRegistration(result, requireOffline: false, liveAccess: true);
      await store.delete(_denialKey(result));
      return result;
    } on ReleasedMobileFailure catch (error) {
      if (!error.temporary) await markDenied(current);
      rethrow;
    } on FormatException {
      await markDenied(current);
      rethrow;
    } on TypeError {
      await markDenied(current);
      rethrow;
    }
  }

  Future<Map<String, dynamic>> verifyRegistration(
    MobileRegistration value, {
    required bool requireOffline,
    bool liveAccess = false,
  }) async {
    if (!value.releasedProtocol ||
        value.deviceId == null ||
        (requireOffline && await store.read(_denialKey(value)) != null)) {
      throw const FormatException('Released device authority is unavailable.');
    }
    final fingerprint = await _fingerprint(
      await _key(value.deviceId!, create: false),
    );
    final access = await _signed(value.accessToken, 'released_mobile_access');
    bool belongs(Map<String, dynamic> claims) =>
        claims['tenant_id'] == value.tenantId &&
        claims['activation_id'] == value.activationId &&
        claims['device_id'] == value.deviceId &&
        claims['platform'] == platform &&
        claims['device_key_fingerprint'] == fingerprint &&
        claims['license_version'] is int &&
        (claims['license_version'] as int) > 0 &&
        claims['entitlement_version'] is int &&
        (claims['entitlement_version'] as int) > 0;
    bool permissionsMatch(Object? raw) {
      if (raw is! List || raw.any((x) => x is! String)) return false;
      final signed = raw.cast<String>().toSet();
      return signed.length == raw.length &&
          signed.length == value.permissions.length &&
          signed.containsAll(value.permissions);
    }

    if (!belongs(access) ||
        access['user_id'].toString() != value.userId ||
        !permissionsMatch(access['permissions']) ||
        (access['expires_at'] as int) - (access['issued_at'] as int) > 900 ||
        (liveAccess &&
            ((access['issued_at'] as int) > _now + 60 ||
                (access['expires_at'] as int) <= _now)) ||
        value.accessExpiresAt.millisecondsSinceEpoch ~/ 1000 !=
            access['expires_at']) {
      throw const FormatException('Invalid signed mobile session.');
    }
    if (value.leaseToken.isEmpty &&
        !requireOffline &&
        value.offlineSessionToken == null)
      return access;
    final entitlement = await _signed(value.leaseToken, 'license_entitlements');
    final session = await _signed(
      value.offlineSessionToken ?? '',
      'released_mobile_offline_session',
    );
    final policy = entitlement['policy'];
    final cap = entitlement['subscription_status'] == 'trial'
        ? 86400
        : entitlement['subscription_status'] == 'active'
        ? 604800
        : 0;
    final platformLimit = platform == 'android'
        ? 'max_android_devices'
        : 'max_ios_devices';
    if (!belongs(entitlement) ||
        !belongs(session) ||
        session['user_id'].toString() != value.userId ||
        !permissionsMatch(session['permissions']) ||
        session['session_version'] != access['session_version'] ||
        session['entitlement_sha256'] !=
            _hex((await Sha256().hash(utf8.encode(value.leaseToken))).bytes) ||
        session['expires_at'] != entitlement['expires_at'] ||
        session['issued_at'] != entitlement['issued_at'] ||
        ![
          'license_id',
          'license_version',
          'subscription_id',
          'entitlement_version',
        ].every(
          (field) =>
              access[field] == entitlement[field] &&
              session[field] == entitlement[field],
        ) ||
        policy is! Map ||
        policy['schema_version'] != 1 ||
        policy['entitlement_version'] != entitlement['entitlement_version'] ||
        policy['mobile'] != true ||
        !['mobile_only', 'all_in_one', 'custom'].contains(policy['edition']) ||
        policy[platformLimit] is! int ||
        (policy[platformLimit] as int) < 1 ||
        policy['offline_verification_seconds'] is! int ||
        cap == 0 ||
        (entitlement['expires_at'] as int) - (entitlement['issued_at'] as int) >
            min(cap, policy['offline_verification_seconds'] as int) ||
        entitlement['subscription_expires_at'] is! int ||
        (entitlement['expires_at'] as int) >
            (entitlement['subscription_expires_at'] as int) ||
        value.leaseExpiresAt.millisecondsSinceEpoch ~/ 1000 !=
            entitlement['expires_at']) {
      throw const FormatException(
        'Invalid signed offline device or user allowance.',
      );
    }
    return entitlement;
  }
}

abstract interface class _ProofKey {
  String get algorithm;
  Future<String> publicMaterial();
  Future<List<int>> fingerprintMaterial();
  Future<String> sign(String payload);
}

class _SoftwareProofKey implements _ProofKey {
  _SoftwareProofKey(this.key);
  final SimpleKeyPair key;
  @override
  String get algorithm => 'ed25519';
  @override
  Future<List<int>> fingerprintMaterial() async =>
      (await key.extractPublicKey()).bytes;
  @override
  Future<String> publicMaterial() async =>
      base64Encode(await fingerprintMaterial());
  @override
  Future<String> sign(String payload) async => base64Encode(
    (await Ed25519().sign(utf8.encode(payload), keyPair: key)).bytes,
  );
}

class _NativeProofKey implements _ProofKey {
  _NativeProofKey(this.device, this.pem);
  static const _channel = MethodChannel('darmaltoon/device-key-v2');
  final String device;
  final String pem;

  static Future<_NativeProofKey> open(
    String device, {
    required bool create,
  }) async {
    try {
      final result = await _channel.invokeMapMethod<String, dynamic>('open', {
        'device': device,
        'create': create,
      });
      final spki = result?['spki'];
      if (spki is! String || base64Decode(spki).length != 91) {
        throw const FormatException('The native P-256 device key is invalid.');
      }
      final encoded = base64Encode(base64Decode(spki));
      final lines = <String>[];
      for (int i = 0; i < encoded.length; i += 64) {
        lines.add(encoded.substring(i, min(i + 64, encoded.length)));
      }
      return _NativeProofKey(
        device,
        '-----BEGIN PUBLIC KEY-----\n' +
            lines.join('\n') +
            '\n-----END PUBLIC KEY-----\n',
      );
    } on PlatformException {
      throw const FormatException(
        'The enrolled native device key is unavailable.',
      );
    } on MissingPluginException {
      throw const FormatException(
        'The platform does not provide released device-key support.',
      );
    }
  }

  @override
  String get algorithm => 'ecdsa-p256-sha256';
  @override
  Future<String> publicMaterial() async => pem;
  @override
  Future<List<int>> fingerprintMaterial() async => utf8.encode(pem);
  @override
  Future<String> sign(String payload) async {
    try {
      final result = await _channel.invokeMethod<String>('sign', {
        'device': device,
        'payload': payload,
      });
      if (result == null || base64Decode(result).length > 72)
        throw const FormatException('Invalid device signature.');
      return result;
    } on PlatformException {
      throw const FormatException(
        'The enrolled native device key cannot sign.',
      );
    }
  }
}

class ReleasedMobileFailure implements Exception {
  const ReleasedMobileFailure(this.status);
  final int status;
  bool get temporary => status == 408 || status == 429 || status >= 500;
  @override
  String toString() =>
      'Released mobile verification failed (' + status.toString() + ').';
}
).hasMatch(manifest)) {
      throw const FormatException('Invalid manifest digest.');
    }
    final review = await _post(
      client,
      '/api/v2/mobile/migration/review',
      {'source_manifest_digest': manifest},
      token: current.accessToken,
      timeout: const Duration(seconds: 20),
    );
    _checkMigrationReview(review, manifest);
    return review;
  }

  Future<void> decideMigration(
    http.Client client,
    MobileRegistration current,
    Map<String, dynamic> review,
    bool consent,
    String password,
  ) async {
    final access = await verifyRegistration(
      current, requireOffline: false, liveAccess: true,
    );
    final manifest = review['source_manifest_digest'] as String;
    _checkMigrationReview(review, manifest);
    final scope = review['scope_digest'] as String;
    final decision = consent ? 'consent' : 'withdraw';
    final tokenDigest = _hex((await Sha256().hash(utf8.encode(current.accessToken))).bytes);
    final digest = _hex((await Sha256().hash(utf8.encode(
      'darmaltoon.mobile-migration-decision.v1\u0000$scope\n$decision\n$tokenDigest',
    ))).bytes);
    final device = current.deviceId!;
    final key = await _key(device, create: false);
    final body = <String, Object?>{
      'source_manifest_digest': manifest,
      'scope_digest': scope,
      'decision': decision,
    };
    final challenge = await _post(
      client, '/api/v2/mobile/migration/challenge', body,
      token: current.accessToken, timeout: const Duration(seconds: 20),
    );
    final envelope = await _signed(
      challenge['challenge_token'] as String, 'released_mobile_migration_challenge',
    );
    for (final field in ['license_id', 'license_version', 'entitlement_version', 'session_version', 'user_id']) {
      if (envelope[field] != access[field]) {
        throw const FormatException('Migration authority changed.');
      }
    }
    final proof = await _prove(
      challenge, key, device, 'released_mobile_migration_challenge',
      'mobile_migration_decision', current: current, migrationDigest: digest,
    );
    final result = await _post(
      client, '/api/v2/mobile/migration/decision',
      {
        ...body,
        'password': password,
        'challenge_token': challenge['challenge_token'],
        'signature': proof,
      },
      token: current.accessToken, timeout: const Duration(seconds: 20),
    );
    _checkMigrationReview(result, manifest);
    if (result['scope_digest'] != scope ||
        result['decision_status'] != (consent ? 'consented' : 'withdrawn')) {
      throw const FormatException('Migration decision was not confirmed.');
    }
  }

  static void _checkMigrationReview(Map<String, dynamic> review, String manifest) {
    final scope = review['scope_digest'];
    final before = review['current'];
    final after = review['proposed'];
    if (scope is! String || !RegExp(r'^[0-9a-f]{64}
    http.Client client,
    MobileRegistration current,
    Duration timeout,
  ) async {
    final device = current.deviceId ?? '';
    try {
      final key = await _key(device, create: false);
      final body = <String, Object?>{'device_id': device};
      final challenge = await _post(
        client,
        '/api/v2/mobile/activation/refresh/challenge',
        body,
        token: current.accessToken,
        timeout: timeout,
      );
      final proof = await _prove(
        challenge,
        key,
        device,
        'released_mobile_refresh_challenge',
        'refresh_entitlement',
        current: current,
      );
      final result = current.withRefreshedSession(
        await _post(
          client,
          '/api/v2/mobile/activation/refresh/complete',
          {
            ...body,
            'challenge_token': challenge['challenge_token'],
            'signature': proof,
          },
          token: current.accessToken,
          timeout: timeout,
        ),
      );
      await verifyRegistration(result, requireOffline: false, liveAccess: true);
      await store.delete(_denialKey(result));
      return result;
    } on ReleasedMobileFailure catch (error) {
      if (!error.temporary) await markDenied(current);
      rethrow;
    } on FormatException {
      await markDenied(current);
      rethrow;
    } on TypeError {
      await markDenied(current);
      rethrow;
    }
  }

  Future<Map<String, dynamic>> verifyRegistration(
    MobileRegistration value, {
    required bool requireOffline,
    bool liveAccess = false,
  }) async {
    if (!value.releasedProtocol ||
        value.deviceId == null ||
        (requireOffline && await store.read(_denialKey(value)) != null)) {
      throw const FormatException('Released device authority is unavailable.');
    }
    final fingerprint = await _fingerprint(
      await _key(value.deviceId!, create: false),
    );
    final access = await _signed(value.accessToken, 'released_mobile_access');
    bool belongs(Map<String, dynamic> claims) =>
        claims['tenant_id'] == value.tenantId &&
        claims['activation_id'] == value.activationId &&
        claims['device_id'] == value.deviceId &&
        claims['platform'] == platform &&
        claims['device_key_fingerprint'] == fingerprint &&
        claims['license_version'] is int &&
        (claims['license_version'] as int) > 0 &&
        claims['entitlement_version'] is int &&
        (claims['entitlement_version'] as int) > 0;
    bool permissionsMatch(Object? raw) {
      if (raw is! List || raw.any((x) => x is! String)) return false;
      final signed = raw.cast<String>().toSet();
      return signed.length == raw.length &&
          signed.length == value.permissions.length &&
          signed.containsAll(value.permissions);
    }

    if (!belongs(access) ||
        access['user_id'].toString() != value.userId ||
        !permissionsMatch(access['permissions']) ||
        (access['expires_at'] as int) - (access['issued_at'] as int) > 900 ||
        (liveAccess &&
            ((access['issued_at'] as int) > _now + 60 ||
                (access['expires_at'] as int) <= _now)) ||
        value.accessExpiresAt.millisecondsSinceEpoch ~/ 1000 !=
            access['expires_at']) {
      throw const FormatException('Invalid signed mobile session.');
    }
    if (value.leaseToken.isEmpty &&
        !requireOffline &&
        value.offlineSessionToken == null)
      return access;
    final entitlement = await _signed(value.leaseToken, 'license_entitlements');
    final session = await _signed(
      value.offlineSessionToken ?? '',
      'released_mobile_offline_session',
    );
    final policy = entitlement['policy'];
    final cap = entitlement['subscription_status'] == 'trial'
        ? 86400
        : entitlement['subscription_status'] == 'active'
        ? 604800
        : 0;
    final platformLimit = platform == 'android'
        ? 'max_android_devices'
        : 'max_ios_devices';
    if (!belongs(entitlement) ||
        !belongs(session) ||
        session['user_id'].toString() != value.userId ||
        !permissionsMatch(session['permissions']) ||
        session['session_version'] != access['session_version'] ||
        session['entitlement_sha256'] !=
            _hex((await Sha256().hash(utf8.encode(value.leaseToken))).bytes) ||
        session['expires_at'] != entitlement['expires_at'] ||
        session['issued_at'] != entitlement['issued_at'] ||
        ![
          'license_id',
          'license_version',
          'subscription_id',
          'entitlement_version',
        ].every(
          (field) =>
              access[field] == entitlement[field] &&
              session[field] == entitlement[field],
        ) ||
        policy is! Map ||
        policy['schema_version'] != 1 ||
        policy['entitlement_version'] != entitlement['entitlement_version'] ||
        policy['mobile'] != true ||
        !['mobile_only', 'all_in_one', 'custom'].contains(policy['edition']) ||
        policy[platformLimit] is! int ||
        (policy[platformLimit] as int) < 1 ||
        policy['offline_verification_seconds'] is! int ||
        cap == 0 ||
        (entitlement['expires_at'] as int) - (entitlement['issued_at'] as int) >
            min(cap, policy['offline_verification_seconds'] as int) ||
        entitlement['subscription_expires_at'] is! int ||
        (entitlement['expires_at'] as int) >
            (entitlement['subscription_expires_at'] as int) ||
        value.leaseExpiresAt.millisecondsSinceEpoch ~/ 1000 !=
            entitlement['expires_at']) {
      throw const FormatException(
        'Invalid signed offline device or user allowance.',
      );
    }
    return entitlement;
  }
}

abstract interface class _ProofKey {
  String get algorithm;
  Future<String> publicMaterial();
  Future<List<int>> fingerprintMaterial();
  Future<String> sign(String payload);
}

class _SoftwareProofKey implements _ProofKey {
  _SoftwareProofKey(this.key);
  final SimpleKeyPair key;
  @override
  String get algorithm => 'ed25519';
  @override
  Future<List<int>> fingerprintMaterial() async =>
      (await key.extractPublicKey()).bytes;
  @override
  Future<String> publicMaterial() async =>
      base64Encode(await fingerprintMaterial());
  @override
  Future<String> sign(String payload) async => base64Encode(
    (await Ed25519().sign(utf8.encode(payload), keyPair: key)).bytes,
  );
}

class _NativeProofKey implements _ProofKey {
  _NativeProofKey(this.device, this.pem);
  static const _channel = MethodChannel('darmaltoon/device-key-v2');
  final String device;
  final String pem;

  static Future<_NativeProofKey> open(
    String device, {
    required bool create,
  }) async {
    try {
      final result = await _channel.invokeMapMethod<String, dynamic>('open', {
        'device': device,
        'create': create,
      });
      final spki = result?['spki'];
      if (spki is! String || base64Decode(spki).length != 91) {
        throw const FormatException('The native P-256 device key is invalid.');
      }
      final encoded = base64Encode(base64Decode(spki));
      final lines = <String>[];
      for (int i = 0; i < encoded.length; i += 64) {
        lines.add(encoded.substring(i, min(i + 64, encoded.length)));
      }
      return _NativeProofKey(
        device,
        '-----BEGIN PUBLIC KEY-----\n' +
            lines.join('\n') +
            '\n-----END PUBLIC KEY-----\n',
      );
    } on PlatformException {
      throw const FormatException(
        'The enrolled native device key is unavailable.',
      );
    } on MissingPluginException {
      throw const FormatException(
        'The platform does not provide released device-key support.',
      );
    }
  }

  @override
  String get algorithm => 'ecdsa-p256-sha256';
  @override
  Future<String> publicMaterial() async => pem;
  @override
  Future<List<int>> fingerprintMaterial() async => utf8.encode(pem);
  @override
  Future<String> sign(String payload) async {
    try {
      final result = await _channel.invokeMethod<String>('sign', {
        'device': device,
        'payload': payload,
      });
      if (result == null || base64Decode(result).length > 72)
        throw const FormatException('Invalid device signature.');
      return result;
    } on PlatformException {
      throw const FormatException(
        'The enrolled native device key cannot sign.',
      );
    }
  }
}

class ReleasedMobileFailure implements Exception {
  const ReleasedMobileFailure(this.status);
  final int status;
  bool get temporary => status == 408 || status == 429 || status >= 500;
  @override
  String toString() =>
      'Released mobile verification failed (' + status.toString() + ').';
}
).hasMatch(scope) ||
        review['source_manifest_digest'] != manifest ||
        before is! Map || after is! Map ||
        before['entitlement_version'] is! int ||
        after['entitlement_version'] != (before['entitlement_version'] as int) + 1 ||
        review['transfer_authorized'] != false ||
        review['publication_authorized'] != false) {
      throw const FormatException('Invalid migration review.');
    }
  }

  Future<MobileRegistration> refresh(
    http.Client client,
    MobileRegistration current,
    Duration timeout,
  ) async {
    final device = current.deviceId ?? '';
    try {
      final key = await _key(device, create: false);
      final body = <String, Object?>{'device_id': device};
      final challenge = await _post(
        client,
        '/api/v2/mobile/activation/refresh/challenge',
        body,
        token: current.accessToken,
        timeout: timeout,
      );
      final proof = await _prove(
        challenge,
        key,
        device,
        'released_mobile_refresh_challenge',
        'refresh_entitlement',
        current: current,
      );
      final result = current.withRefreshedSession(
        await _post(
          client,
          '/api/v2/mobile/activation/refresh/complete',
          {
            ...body,
            'challenge_token': challenge['challenge_token'],
            'signature': proof,
          },
          token: current.accessToken,
          timeout: timeout,
        ),
      );
      await verifyRegistration(result, requireOffline: false, liveAccess: true);
      await store.delete(_denialKey(result));
      return result;
    } on ReleasedMobileFailure catch (error) {
      if (!error.temporary) await markDenied(current);
      rethrow;
    } on FormatException {
      await markDenied(current);
      rethrow;
    } on TypeError {
      await markDenied(current);
      rethrow;
    }
  }

  Future<Map<String, dynamic>> verifyRegistration(
    MobileRegistration value, {
    required bool requireOffline,
    bool liveAccess = false,
  }) async {
    if (!value.releasedProtocol ||
        value.deviceId == null ||
        (requireOffline && await store.read(_denialKey(value)) != null)) {
      throw const FormatException('Released device authority is unavailable.');
    }
    final fingerprint = await _fingerprint(
      await _key(value.deviceId!, create: false),
    );
    final access = await _signed(value.accessToken, 'released_mobile_access');
    bool belongs(Map<String, dynamic> claims) =>
        claims['tenant_id'] == value.tenantId &&
        claims['activation_id'] == value.activationId &&
        claims['device_id'] == value.deviceId &&
        claims['platform'] == platform &&
        claims['device_key_fingerprint'] == fingerprint &&
        claims['license_version'] is int &&
        (claims['license_version'] as int) > 0 &&
        claims['entitlement_version'] is int &&
        (claims['entitlement_version'] as int) > 0;
    bool permissionsMatch(Object? raw) {
      if (raw is! List || raw.any((x) => x is! String)) return false;
      final signed = raw.cast<String>().toSet();
      return signed.length == raw.length &&
          signed.length == value.permissions.length &&
          signed.containsAll(value.permissions);
    }

    if (!belongs(access) ||
        access['user_id'].toString() != value.userId ||
        !permissionsMatch(access['permissions']) ||
        (access['expires_at'] as int) - (access['issued_at'] as int) > 900 ||
        (liveAccess &&
            ((access['issued_at'] as int) > _now + 60 ||
                (access['expires_at'] as int) <= _now)) ||
        value.accessExpiresAt.millisecondsSinceEpoch ~/ 1000 !=
            access['expires_at']) {
      throw const FormatException('Invalid signed mobile session.');
    }
    if (value.leaseToken.isEmpty &&
        !requireOffline &&
        value.offlineSessionToken == null)
      return access;
    final entitlement = await _signed(value.leaseToken, 'license_entitlements');
    final session = await _signed(
      value.offlineSessionToken ?? '',
      'released_mobile_offline_session',
    );
    final policy = entitlement['policy'];
    final cap = entitlement['subscription_status'] == 'trial'
        ? 86400
        : entitlement['subscription_status'] == 'active'
        ? 604800
        : 0;
    final platformLimit = platform == 'android'
        ? 'max_android_devices'
        : 'max_ios_devices';
    if (!belongs(entitlement) ||
        !belongs(session) ||
        session['user_id'].toString() != value.userId ||
        !permissionsMatch(session['permissions']) ||
        session['session_version'] != access['session_version'] ||
        session['entitlement_sha256'] !=
            _hex((await Sha256().hash(utf8.encode(value.leaseToken))).bytes) ||
        session['expires_at'] != entitlement['expires_at'] ||
        session['issued_at'] != entitlement['issued_at'] ||
        ![
          'license_id',
          'license_version',
          'subscription_id',
          'entitlement_version',
        ].every(
          (field) =>
              access[field] == entitlement[field] &&
              session[field] == entitlement[field],
        ) ||
        policy is! Map ||
        policy['schema_version'] != 1 ||
        policy['entitlement_version'] != entitlement['entitlement_version'] ||
        policy['mobile'] != true ||
        !['mobile_only', 'all_in_one', 'custom'].contains(policy['edition']) ||
        policy[platformLimit] is! int ||
        (policy[platformLimit] as int) < 1 ||
        policy['offline_verification_seconds'] is! int ||
        cap == 0 ||
        (entitlement['expires_at'] as int) - (entitlement['issued_at'] as int) >
            min(cap, policy['offline_verification_seconds'] as int) ||
        entitlement['subscription_expires_at'] is! int ||
        (entitlement['expires_at'] as int) >
            (entitlement['subscription_expires_at'] as int) ||
        value.leaseExpiresAt.millisecondsSinceEpoch ~/ 1000 !=
            entitlement['expires_at']) {
      throw const FormatException(
        'Invalid signed offline device or user allowance.',
      );
    }
    return entitlement;
  }
}

abstract interface class _ProofKey {
  String get algorithm;
  Future<String> publicMaterial();
  Future<List<int>> fingerprintMaterial();
  Future<String> sign(String payload);
}

class _SoftwareProofKey implements _ProofKey {
  _SoftwareProofKey(this.key);
  final SimpleKeyPair key;
  @override
  String get algorithm => 'ed25519';
  @override
  Future<List<int>> fingerprintMaterial() async =>
      (await key.extractPublicKey()).bytes;
  @override
  Future<String> publicMaterial() async =>
      base64Encode(await fingerprintMaterial());
  @override
  Future<String> sign(String payload) async => base64Encode(
    (await Ed25519().sign(utf8.encode(payload), keyPair: key)).bytes,
  );
}

class _NativeProofKey implements _ProofKey {
  _NativeProofKey(this.device, this.pem);
  static const _channel = MethodChannel('darmaltoon/device-key-v2');
  final String device;
  final String pem;

  static Future<_NativeProofKey> open(
    String device, {
    required bool create,
  }) async {
    try {
      final result = await _channel.invokeMapMethod<String, dynamic>('open', {
        'device': device,
        'create': create,
      });
      final spki = result?['spki'];
      if (spki is! String || base64Decode(spki).length != 91) {
        throw const FormatException('The native P-256 device key is invalid.');
      }
      final encoded = base64Encode(base64Decode(spki));
      final lines = <String>[];
      for (int i = 0; i < encoded.length; i += 64) {
        lines.add(encoded.substring(i, min(i + 64, encoded.length)));
      }
      return _NativeProofKey(
        device,
        '-----BEGIN PUBLIC KEY-----\n' +
            lines.join('\n') +
            '\n-----END PUBLIC KEY-----\n',
      );
    } on PlatformException {
      throw const FormatException(
        'The enrolled native device key is unavailable.',
      );
    } on MissingPluginException {
      throw const FormatException(
        'The platform does not provide released device-key support.',
      );
    }
  }

  @override
  String get algorithm => 'ecdsa-p256-sha256';
  @override
  Future<String> publicMaterial() async => pem;
  @override
  Future<List<int>> fingerprintMaterial() async => utf8.encode(pem);
  @override
  Future<String> sign(String payload) async {
    try {
      final result = await _channel.invokeMethod<String>('sign', {
        'device': device,
        'payload': payload,
      });
      if (result == null || base64Decode(result).length > 72)
        throw const FormatException('Invalid device signature.');
      return result;
    } on PlatformException {
      throw const FormatException(
        'The enrolled native device key cannot sign.',
      );
    }
  }
}

class ReleasedMobileFailure implements Exception {
  const ReleasedMobileFailure(this.status);
  final int status;
  bool get temporary => status == 408 || status == 429 || status >= 500;
  @override
  String toString() =>
      'Released mobile verification failed (' + status.toString() + ').';
}
