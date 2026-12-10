import 'dart:convert';
import 'dart:io';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_read_workspace.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:cryptography/cryptography.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

class MemoryStore implements SecureStore {
  final values = <String, String>{};
  @override
  Future<String?> read(String key) async => values[key];
  @override
  Future<void> write(String key, String value) async {
    values[key] = value;
  }

  @override
  Future<void> delete(String key) async {
    values.remove(key);
  }
}

void main() {
  final now = DateTime.utc(2026, 12, 6, 12);
  final epoch = now.millisecondsSinceEpoch ~/ 1000;
  final revision = List.filled(64, 'a').join();
  final algorithm = Ed25519();
  late KeyPair key;
  late MobileRegistration registration;
  late MobileBranchScope scope;
  late Map<String, dynamic> preview;
  late Map<String, dynamic> claims;

  String url(List<int> bytes) => base64UrlEncode(bytes).replaceAll('=', '');
  Future<String> sign(Map<String, dynamic> data) async {
    final payload = utf8.encode(jsonEncode(data));
    final signature = await algorithm.sign(payload, keyPair: key);
    return 'v1.${url(payload)}.${url(signature.bytes)}';
  }

  Future<String> hash(String value) async =>
      (await Sha256().hash(utf8.encode(value))).bytes
          .map((b) => b.toRadixString(16).padLeft(2, '0'))
          .join();

  setUp(() async {
    key = await algorithm.newKeyPair();
    final publicKey = (await key.extractPublicKey()) as SimplePublicKey;
    final lease = await sign({
      'v': 1,
      'tenant_id': 'tenant',
      'activation_id': 'activation',
      'device_id': 'device',
      'subscription_status': 'active',
      'issued_at': epoch - 60,
      'expires_at': epoch + 3600,
    });
    registration = MobileRegistration(
      tenantId: 'tenant',
      tenantName: 'Test',
      activationId: 'activation',
      deviceId: 'device',
      accessToken: 'access',
      accessExpiresAt: now.add(const Duration(hours: 1)),
      leaseToken: lease,
      leaseExpiresAt: now.add(const Duration(hours: 1)),
      leasePublicKey: base64Encode(publicKey.bytes),
      userId: '1',
      userName: 'User',
      userEmail: 'test@example.invalid',
      permissions: ['pos.sell'],
    );
    preview = {
      'schema_version': 1,
      'tenant_id': 'tenant',
      'user_id': '1',
      'mode': 'assigned',
      'revision': revision,
      'enforcement': 'preview_only',
      'offline_authorized': false,
      'permissions': ['pos.sell'],
      'branch_ids': ['a', 'b'],
      'location_ids': ['la', 'lb'],
      'branches': [
        {'id': 'a', 'name': 'A'},
        {'id': 'b', 'name': 'B'},
      ],
      'locations': [
        {'id': 'la', 'branch_id': 'a', 'name': 'A stock'},
        {'id': 'lb', 'branch_id': 'b', 'name': 'B stock'},
      ],
    };
    scope = MobileBranchScope.fromJson(preview, registration);
    claims = {
      'v': 1,
      'schema_version': 1,
      'purpose': 'mobile_branch_offline',
      'tenant_id': 'tenant',
      'user_id': '1',
      'activation_id': 'activation',
      'device_id': 'device',
      'mode': 'assigned',
      'revision': revision,
      'branch_ids': ['a', 'b'],
      'location_ids': ['la', 'lb'],
      'permissions': ['pos.sell'],
      'locations': [
        {'id': 'la', 'branch_id': 'a'},
        {'id': 'lb', 'branch_id': 'b'},
      ],
      'session_sha256': await hash(registration.accessToken),
      'activation_lease_sha256': await hash(lease),
      'issued_at': epoch,
      'expires_at': epoch + 900,
    };
  });

  Future<VerifiedMobileBranchGrant> verify(
    String token, {
    DateTime? time,
    DateTime? lastSeen,
  }) => MobileOfflineBranchGrantVerifier().verify(
    token: token,
    registration: registration,
    scope: scope,
    now: time ?? now,
    lastSeen: lastSeen ?? now,
  );

  test(
    'valid grant isolates authorized branches and never selects legacy DB',
    () async {
      final grant = await verify(await sign(claims));
      final a = await grant.databaseScope('a');
      final b = await grant.databaseScope('b');
      expect(a.databaseName, isNot(b.databaseName));
      expect(
        a.databaseName,
        isNot(LocalDatabaseScope.forTenant('tenant').databaseName),
      );
      expect((await grant.databaseScope('a')).databaseName, a.databaseName);
      await expectLater(grant.databaseScope('foreign'), throwsFormatException);
    },
  );

  test(
    'validly signed wrong identity, scope, purpose and duration fail closed',
    () async {
      for (final change in [
        {'tenant_id': 'foreign'},
        {'user_id': '2'},
        {'activation_id': 'other'},
        {'device_id': 'other'},
        {'purpose': 'desktop_branch_offline'},
        {'mode': 'all'},
        {'revision': List.filled(64, 'b').join()},
        {
          'permissions': ['pos.sell', 'accounting.manage'],
        },
        {
          'branch_ids': ['a', 'a'],
        },
        {
          'location_ids': ['la', 'foreign'],
        },
        {
          'locations': [
            {'id': 'la', 'branch_id': 'b'},
            {'id': 'lb', 'branch_id': 'a'},
          ],
        },
        {'session_sha256': 'other'},
        {'activation_lease_sha256': 'other'},
        {'expires_at': epoch + 901},
        {'issued_at': epoch + 1},
      ]) {
        await expectLater(
          verify(await sign({...claims, ...change})),
          throwsFormatException,
        );
      }
    },
  );

  test('tampering, expiry and rollback reject the grant', () async {
    final token = await sign(claims);
    final pieces = token.split('.');
    final altered = url(
      utf8.encode(jsonEncode({...claims, 'user_id': 'other'})),
    );
    await expectLater(
      verify('v1.$altered.${pieces[2]}'),
      throwsFormatException,
    );
    await expectLater(
      verify(token, time: now.add(const Duration(minutes: 15))),
      throwsFormatException,
    );
    await expectLater(
      verify(token, lastSeen: now.add(const Duration(seconds: 1))),
      throwsFormatException,
    );
  });

  test(
    'storage identity separates every binding and preserves legacy names',
    () async {
      Future<String> name({
        String tenant = 'Tenant',
        String user = '1',
        String activation = 'activation',
        String device = 'device',
        String branch = 'a',
        String? rev,
      }) async => (await LocalDatabaseScope.forBranch(
        tenantId: tenant,
        userId: user,
        activationId: activation,
        deviceId: device,
        branchId: branch,
        revision: rev ?? revision,
      )).databaseName;
      final original = await name();
      for (final other in [
        await name(tenant: 'tenant'),
        await name(user: '2'),
        await name(activation: 'other'),
        await name(device: 'other'),
        await name(branch: 'b'),
        await name(rev: List.filled(64, 'b').join()),
      ]) {
        expect(other, isNot(original));
      }
      expect(
        original,
        matches(RegExp(r'^businessos_pharmacy_branch~[a-f0-9]{64}$')),
      );
      expect(
        LocalDatabaseScope.forTenant('Tenant').databaseName,
        'businessos_pharmacy_tenant',
      );
      await expectLater(name(branch: ''), throwsFormatException);
      await expectLater(name(rev: 'bad'), throwsFormatException);
    },
  );
  test('protected grant survives restart and rejects rollback and revocation replay', () async {
    final secure = MemoryStore();
    final registrations = MobileRegistrationRepository(secure);
    await secure.write('installation_id', 'device');
    await registrations.save(registration);
    var time = now;
    MobileBranchGrantStore open() => MobileBranchGrantStore(
      store: secure,
      registrations: registrations,
      clock: () => time,
    );
    final token = await sign(claims);
    await open().installOnline(token: token, previewScope: preview);
    expect((await open().authorize()).scope.revision, revision);
    time = now.add(const Duration(seconds: 30));
    await open().authorize();
    time = now.add(const Duration(seconds: 29));
    await expectLater(open().authorize(), throwsFormatException);
    time = now.add(const Duration(seconds: 31));
    await open().invalidate();
    await expectLater(open().authorize(), throwsFormatException);
    await expectLater(
      open().installOnline(token: token, previewScope: preview),
      throwsFormatException,
    );
    time = now.add(const Duration(seconds: 32));
    final newer = await sign({
      ...claims,
      'issued_at': epoch + 32,
      'expires_at': epoch + 900,
    });
    await open().installOnline(token: newer, previewScope: preview);
    await open().authorize();
    await secure.write('installation_id', 'other-device');
    await expectLater(open().authorize(), throwsFormatException);
  });

  test(
    'refreshed assignment rejects old grant and retains pending work',
    () async {
      final secure = MemoryStore();
      final registrations = MobileRegistrationRepository(secure);
      await secure.write('installation_id', 'device');
      await registrations.save(registration);
      var time = now;
      final grants = MobileBranchGrantStore(
        store: secure,
        registrations: registrations,
        clock: () => time,
      );
      final oldToken = await sign(claims);
      await grants.installOnline(token: oldToken, previewScope: preview);
      final oldGrant = await grants.authorize();
      final oldDatabase = await oldGrant.databaseScope('a');
      final digest = await Sha256().hash(
        utf8.encode(jsonEncode(['branch-pending-v1', 'tenant', '1'])),
      );
      final pendingKey =
          'pharmacy.branch.pending.${base64UrlEncode(digest.bytes)}';
      const pending = '[{"branch":"b","idempotency_key":"pending-sale"}]';
      await secure.write(pendingKey, pending);
      time = now.add(const Duration(seconds: 32));
      final nextRevision = List.filled(64, 'b').join();
      final narrower = {
        ...preview,
        'revision': nextRevision,
        'branch_ids': ['a'],
        'location_ids': ['la'],
        'branches': [
          {'id': 'a', 'name': 'A'},
        ],
        'locations': [
          {'id': 'la', 'branch_id': 'a', 'name': 'A stock'},
        ],
      };
      final nextToken = await sign({
        ...claims,
        'revision': nextRevision,
        'branch_ids': ['a'],
        'location_ids': ['la'],
        'locations': [
          {'id': 'la', 'branch_id': 'a'},
        ],
        'issued_at': epoch + 32,
      });
      await grants.installOnline(token: nextToken, previewScope: narrower);
      final current = await grants.authorize();
      expect(current.scope.revision, nextRevision);
      await expectLater(current.databaseScope('b'), throwsFormatException);
      expect(
        (await current.databaseScope('a')).databaseName,
        isNot(oldDatabase.databaseName),
      );
      await expectLater(
        grants.installOnline(token: oldToken, previewScope: preview),
        throwsFormatException,
      );
      expect((await grants.authorize()).scope.revision, nextRevision);
      expect(await secure.read(pendingKey), pending);
      await grants.invalidate();
      await expectLater(grants.authorize(), throwsFormatException);
      expect(await secure.read(pendingKey), pending);
    },
  );

  test(
    'missing or corrupt protected record and expired grant fail closed',
    () async {
      final secure = MemoryStore();
      final registrations = MobileRegistrationRepository(secure);
      await secure.write('installation_id', 'device');
      await registrations.save(registration);
      var time = now;
      final grants = MobileBranchGrantStore(
        store: secure,
        registrations: registrations,
        clock: () => time,
      );
      await expectLater(grants.authorize(), throwsFormatException);
      final token = await sign(claims);
      await grants.installOnline(token: token, previewScope: preview);
      time = now.add(const Duration(minutes: 15));
      await expectLater(grants.authorize(), throwsFormatException);
      await secure.write(
        MobileBranchGrantStore.storageKey,
        '{"v":1,"seen_ms":0,"issued_ms":1}',
      );
      await expectLater(grants.authorize(), throwsFormatException);
      await expectLater(grants.invalidate(), throwsFormatException);
    },
  );
  test(
    'isolated workspace persists separate branch rows and atomic checkpoints',
    () async {
      final secure = MemoryStore();
      final registrations = MobileRegistrationRepository(secure);
      await secure.write('installation_id', 'device');
      await registrations.save(registration);
      final grants = MobileBranchGrantStore(
        store: secure,
        registrations: registrations,
        clock: () => now,
      );
      await grants.installOnline(
        token: await sign(claims),
        previewScope: preview,
      );
      final directory = await Directory.systemTemp.createTemp(
        'branch-workspace-test-',
      );
      addTearDown(() => directory.delete(recursive: true));
      var foreign = false;
      var move = false;
      final seenCursors = <String?>[];
      final workspace = MobileBranchReadWorkspace(
        grants: grants,
        openDatabase: (scope) => PharmacyDatabase(
          NativeDatabase(
            File('${directory.path}/${scope.databaseName}.sqlite'),
          ),
        ),
        loadPage: (grant, stream, cursor) async {
          seenCursors.add(cursor);
          return SyncPullPage(
            stream: stream,
            data: [
              {
                'id': 'a1',
                'branch_id': move ? 'b' : 'a',
                'stock_location_id': foreign ? 'foreign' : (move ? 'lb' : 'la'),
              },
              {'id': 'b1', 'branch_id': 'b', 'stock_location_id': 'lb'},
            ],
            nextCursor: cursor == null
                ? 'bs1.cGF5bG9hZA.$revision'
                : 'bs1.bmV4dA.$revision',
            hasMore: false,
          );
        },
      );
      await workspace.refreshPage('a', 'inventory');
      await workspace.refreshPage('b', 'inventory');
      expect((await workspace.rows('a', 'inventory')).single['id'], 'a1');
      expect((await workspace.rows('b', 'inventory')).single['id'], 'b1');
      expect(seenCursors, [null, null]);
      foreign = true;
      await expectLater(
        workspace.refreshPage('a', 'inventory'),
        throwsA(isA<MobileSyncException>()),
      );
      expect((await workspace.rows('a', 'inventory')).single['id'], 'a1');
      foreign = false;
      move = true;
      await workspace.refreshPage('a', 'inventory');
      expect(seenCursors.last, 'bs1.cGF5bG9hZA.$revision');
      expect(await workspace.rows('a', 'inventory'), isEmpty);
      await expectLater(
        workspace.rows('foreign', 'inventory'),
        throwsFormatException,
      );
      await expectLater(
        workspace.rows('a', 'branch_transfers'),
        throwsA(isA<MobileSyncException>()),
      );
      await grants.invalidate();
      await expectLater(
        workspace.rows('a', 'inventory'),
        throwsFormatException,
      );
    },
  );
}
