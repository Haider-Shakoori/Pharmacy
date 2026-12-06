import 'dart:convert';
import 'dart:io';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_command_journal.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_pos_workspace.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_repository.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:cryptography/cryptography.dart';
import 'package:drift/native.dart';
import 'package:flutter_test/flutter_test.dart';

class _Store implements SecureStore {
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

String _hex(List<int> bytes) =>
    bytes.map((x) => x.toRadixString(16).padLeft(2, '0')).join();
String _url(List<int> bytes) => base64UrlEncode(bytes).replaceAll('=', '');

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  test(
    'released offline authority binds key, user, policy and pinned signer',
    () async {
      final algorithm = Ed25519();
      final server = await algorithm.newKeyPair();
      final public = base64Encode((await server.extractPublicKey()).bytes);
      final seed = List<int>.generate(32, (i) => i + 1);
      final device = await algorithm.newKeyPairFromSeed(seed);
      final fingerprint = _hex(
        (await Sha256().hash([
          ...utf8.encode('ed25519'),
          0,
          ...(await device.extractPublicKey()).bytes,
        ])).bytes,
      );
      final store = _Store();
      await store.write('installation_id', 'device-a');
      await store.write(
        'darmaltoon.released-mobile.key.v2.device-a',
        base64Encode(seed),
      );
      await store.write(ReleasedMobileProtocol.marker, '1');
      final verifier = ReleasedMobileProtocol(
        store: store,
        publicKey: public,
        platform: 'android',
        useNativeKey: false,
      );
      Future<String> sign(Map<String, Object?> claims) async {
        final bytes = utf8.encode(jsonEncode(claims));
        final sig = await algorithm.sign(bytes, keyPair: server);
        return 'v1.${_url(bytes)}.${_url(sig.bytes)}';
      }

      const now = 1796500000;
      final identity = <String, Object?>{
        'v': 1,
        'tenant_id': 'tenant-a',
        'subscription_id': 'subscription-a',
        'license_id': 'license-a',
        'license_version': 1,
        'entitlement_version': 1,
        'activation_id': 'activation-a',
        'device_id': 'device-a',
        'platform': 'android',
        'device_key_fingerprint': fingerprint,
        'issued_at': now,
      };
      final access = await sign({
        ...identity,
        'purpose': 'released_mobile_access',
        'user_id': 7,
        'session_version': 2,
        'permissions': ['pos.sell', 'inventory.adjust'],
        'expires_at': now + 900,
      });
      final lease = await sign({
        ...identity,
        'purpose': 'license_entitlements',
        'subscription_status': 'trial',
        'subscription_expires_at': now + 86400,
        'expires_at': now + 3600,
        'policy': {
          'schema_version': 1,
          'edition': 'mobile_only',
          'entitlement_version': 1,
          'mobile': true,
          'max_android_devices': 1,
          'max_ios_devices': 0,
          'offline_verification_seconds': 3600,
        },
      });
      final session = await sign({
        ...identity,
        'purpose': 'released_mobile_offline_session',
        'user_id': 7,
        'session_version': 2,
        'permissions': ['pos.sell', 'inventory.adjust'],
        'entitlement_sha256': _hex(
          (await Sha256().hash(utf8.encode(lease))).bytes,
        ),
        'expires_at': now + 3600,
      });
      MobileRegistration registration({
        String user = '7',
        List<String> permissions = const ['pos.sell', 'inventory.adjust'],
        String? offlineSession,
      }) => MobileRegistration(
        tenantId: 'tenant-a',
        tenantName: 'Fixture',
        activationId: 'activation-a',
        deviceId: 'device-a',
        accessToken: access,
        accessExpiresAt: DateTime.fromMillisecondsSinceEpoch(
          (now + 900) * 1000,
          isUtc: true,
        ),
        leaseToken: lease,
        leaseExpiresAt: DateTime.fromMillisecondsSinceEpoch(
          (now + 3600) * 1000,
          isUtc: true,
        ),
        userId: user,
        userName: 'Fixture User',
        userEmail: 'fixture@example.test',
        permissions: permissions,
        releasedProtocol: true,
        offlineSessionToken: offlineSession ?? session,
      );
      final valid = registration();
      expect(await verifier.requiredForInstallation(), isTrue);
      expect(
        (await verifier.verifyRegistration(
          valid,
          requireOffline: true,
        ))['platform'],
        'android',
      );
      expect(
        MobileRegistration.fromJson(valid.toJson()).offlineSessionToken,
        session,
      );
      await expectLater(
        verifier.verifyRegistration(
          registration(user: '8'),
          requireOffline: true,
        ),
        throwsFormatException,
      );
      await expectLater(
        verifier.verifyRegistration(
          registration(permissions: ['pos.sell', 'users.manage']),
          requireOffline: true,
        ),
        throwsFormatException,
      );
      await expectLater(
        verifier.verifyRegistration(
          registration(offlineSession: access),
          requireOffline: true,
        ),
        throwsFormatException,
      );
      await expectLater(
        ReleasedMobileProtocol(
          store: store,
          publicKey: public,
          platform: 'ios',
        ).verifyRegistration(valid, requireOffline: true),
        throwsFormatException,
      );
      final revision = List.filled(64, 'a').join();
      final preview = <String, dynamic>{
        'schema_version': 1,
        'tenant_id': valid.tenantId,
        'user_id': valid.userId,
        'mode': 'assigned',
        'revision': revision,
        'enforcement': 'preview_only',
        'offline_authorized': false,
        'permissions': ['pos.sell', 'inventory.adjust'],
        'branch_ids': ['b'],
        'location_ids': ['loc'],
        'branches': [
          {'id': 'b', 'name': 'Branch'},
        ],
        'locations': [
          {'id': 'loc', 'branch_id': 'b', 'name': 'Stock'},
        ],
      };
      final claims = <String, Object?>{
        ...identity,
        'schema_version': 1,
        'purpose': 'released_mobile_branch_offline',
        'user_id': valid.userId,
        'session_version': 2,
        'mode': 'assigned',
        'revision': revision,
        'branch_ids': ['b'],
        'location_ids': ['loc'],
        'permissions': ['pos.sell', 'inventory.adjust'],
        'locations': [
          {'id': 'loc', 'branch_id': 'b'},
        ],
        'session_sha256': _hex(
          (await Sha256().hash(utf8.encode(access))).bytes,
        ),
        'activation_lease_sha256': _hex(
          (await Sha256().hash(utf8.encode(lease))).bytes,
        ),
        'offline_session_sha256': _hex(
          (await Sha256().hash(utf8.encode(session))).bytes,
        ),
        'expires_at': now + 900,
      };
      var clock = DateTime.fromMillisecondsSinceEpoch(now * 1000, isUtc: true);
      final grant = await sign(claims);
      final scope = MobileBranchScope.fromJson(preview, valid);
      final branchVerifier = MobileOfflineBranchGrantVerifier(
        released: verifier,
      );
      final registrations = MobileRegistrationRepository(store);
      final withAuthority = MobileRegistration.fromJson({
        ...valid.toJson(),
        'branch_authority': {'token': grant, 'scope': preview},
      });
      expect(withAuthority.branchAuthority?['token'], grant);
      await registrations.save(withAuthority);
      final grants = MobileBranchGrantStore(
        store: store,
        registrations: registrations,
        released: verifier,
        clock: () => clock,
      );
      await grants.installCurrentReleased();
      expect((await grants.authorize()).scope.revision, revision);
      final directory = await Directory.systemTemp.createTemp(
        'branch-pos-test-',
      );
      addTearDown(() => directory.delete(recursive: true));
      PharmacyDatabase open(LocalDatabaseScope namespace) => PharmacyDatabase(
        NativeDatabase(
          File('${directory.path}/${namespace.databaseName}.sqlite'),
        ),
      );
      var badSnapshot = false;
      var includeStock = true;
      var badAck = true;
      final sent = <String>[];
      final stamp = clock.toIso8601String();
      final workspace = MobileBranchPosWorkspace(
        grants: grants,
        registrations: registrations,
        store: store,
        openDatabase: open,
        pull: (registration, authority, stream, cursor) async {
          expect(cursor, isNull);
          final rows = switch (stream) {
            'medicines' => <Map<String, dynamic>>[
              {
                'id': 'med',
                'brand_name': 'Medicine',
                'sale_unit': 'tablet',
                'is_active': true,
                'is_deleted': false,
                'prescription_required': false,
                'server_updated_at': stamp,
              },
            ],
            'stock_locations' => <Map<String, dynamic>>[
              {
                'id': 'loc',
                'branch_id': 'b',
                'code': 'MAIN',
                'name': 'Stock',
                'is_active': true,
                'is_deleted': false,
                'server_updated_at': stamp,
              },
            ],
            'inventory' => <Map<String, dynamic>>[
              if (includeStock)
                {
                  'id': 'batch',
                  'branch_id': 'b',
                  'stock_location_id': badSnapshot ? 'foreign' : 'loc',
                  'medicine_id': 'med',
                  'batch_number': 'LOT',
                  'available_quantity': '10',
                  'sale_price': '10',
                  'purchase_cost': '4',
                  'status': 'active',
                  'is_deleted': false,
                  'server_updated_at': stamp,
                },
            ],
            _ => throw StateError(stream),
          };
          return SyncPullPage(
            stream: stream,
            data: rows,
            nextCursor: rows.isEmpty ? null : 'cursor',
            hasMore: false,
          );
        },
        push: (registration, authority, branch, events) async {
          expect(branch, 'b');
          expect(events.single.payload['stock_location_id'], 'loc');
          sent.add(events.single.idempotencyKey);
          return [
            SyncPushResult(
              idempotencyKey: events.single.idempotencyKey,
              status: 'accepted',
              serverId: badAck ? null : 'server-sale',
            ),
          ];
        },
      );
      final request = OfflinePosCheckoutRequest(
        stockLocationId: 'loc',
        cashierUserId: '7',
        permissions: {'pos.sell'},
        lines: [
          const OfflinePosLineInput(
            medicineId: 'med',
            quantity: '1',
            unitPrice: '10',
          ),
        ],
        payments: [const OfflinePosPaymentInput(method: 'cash', amount: '10')],
      );
      await expectLater(
        workspace.checkout('b', request),
        throwsA(isA<MobileSyncException>()),
      );
      await workspace.prepare('b');
      expect(
        (await workspace.catalog(
          'b',
          'loc',
          '',
        )).single.availableQuantity.toString(),
        '10.0000',
      );
      badSnapshot = true;
      await expectLater(
        workspace.prepare('b'),
        throwsA(isA<MobileSyncException>()),
      );
      expect((await workspace.catalog('b', 'loc', '')).length, 1);
      badSnapshot = false;
      await expectLater(
        workspace.catalog('b', 'foreign', ''),
        throwsA(isA<MobileSyncException>()),
      );
      expect(await workspace.pendingBranches(), isEmpty);
      final result = await workspace.checkout('b', request);
      expect(await workspace.pendingBranches(), ['b']);
      await expectLater(
        workspace.prepare('b'),
        throwsA(isA<MobileSyncException>()),
      );
      await expectLater(
        workspace.syncSales('b'),
        throwsA(isA<MobileSyncException>()),
      );
      final branchDb = open(
        await (await grants.authorize()).databaseScope('b'),
      );
      final status = await MobileSyncRepository(branchDb).status();
      expect(status.pending, 1);
      await branchDb.customStatement(
        "UPDATE sync_outbox_entries SET next_attempt_at=NULL WHERE status='retry'",
      );
      await branchDb.close();
      badAck = false;
      expect((await workspace.syncSales('b')).pending, 0);
      expect(await workspace.pendingBranches(), isEmpty);
      expect(sent, [result.idempotencyKey, result.idempotencyKey]);
      includeStock = false;
      await workspace.prepare('b');
      expect(await workspace.catalog('b', 'loc', ''), isEmpty);
      includeStock = true;
      await workspace.prepare('b');
      final transferHash = await Sha256().hash(
        utf8.encode(
          jsonEncode(['branch-transfer-v1', valid.tenantId, valid.userId]),
        ),
      );
      final transferKey =
          'pharmacy.branch.transfer.${base64UrlEncode(transferHash.bytes)}';
      await store.write('$transferKey.stock_epoch', 'changed');
      await expectLater(
        workspace.checkout('b', request),
        throwsA(isA<MobileSyncException>()),
      );
      await workspace.prepare('b');
      await store.write(transferKey, '{}');
      await expectLater(
        workspace.prepare('b'),
        throwsA(isA<MobileSyncException>()),
      );
      await expectLater(
        workspace.checkout('b', request),
        throwsA(isA<MobileSyncException>()),
      );
      await store.delete(transferKey);
      final originalScope = await (await grants.authorize()).databaseScope('b');
      final retainedSale = await workspace.checkout('b', request);
      final newRevision = List.filled(64, 'b').join();
      clock = clock.add(const Duration(seconds: 1));
      final renewedToken = await sign({
        ...claims,
        'issued_at': now + 1,
        'revision': newRevision,
      });
      final renewed = MobileRegistration.fromJson({
        ...valid.toJson(),
        'branch_authority': {
          'token': renewedToken,
          'scope': {...preview, 'revision': newRevision},
        },
      });
      await registrations.save(renewed);
      await grants.installCurrentReleased();
      expect(await workspace.pendingBranches(), isEmpty);
      await expectLater(
        workspace.checkout('b', request),
        throwsA(isA<MobileSyncException>()),
      );
      expect(await workspace.reconcileRetainedSales('b'), 1);
      expect(sent.last, retainedSale.idempotencyKey);
      final originalDb = open(originalScope);
      expect((await MobileSyncRepository(originalDb).status()).pending, 0);
      await originalDb.close();
      await workspace.prepare('b');
      expect(await workspace.catalog('b', 'loc', ''), hasLength(1));
      final originalCommands = <Map<String, dynamic>>[];
      var mode = 'timeout';
      final commands = MobileBranchCommandJournal(
        grants: grants,
        registrations: registrations,
        store: store,
        openDatabase: open,
        send: (_, authority, command) async {
          originalCommands.add(command.toRecord());
          expect(authority.scope.revision, newRevision);
          if (mode == 'timeout') {
            throw const MobileSyncException('Connection unavailable.');
          }
          return SyncPushResult(
            idempotencyKey: command.key,
            status: mode,
            serverId: mode == 'accepted' ? 'server-write-off' : null,
          );
        },
      );
      final details = <String, Object?>{
        'batch_id': '01J00000000000000000000001',
        'quantity': '2',
        'reason': 'Expired stock',
      };
      await expectLater(
        commands.submit(
          type: MobileBranchCommandType.expiredWriteOff,
          branch: 'b',
          location: 'foreign',
          details: details,
        ),
        throwsA(isA<MobileSyncException>()),
      );
      expect(await commands.pending(), isNull);
      await expectLater(
        commands.submit(
          type: MobileBranchCommandType.expiredWriteOff,
          branch: 'b',
          location: 'loc',
          details: details,
        ),
        throwsA(isA<MobileSyncException>()),
      );
      final retained = await commands.pending();
      expect(retained?['status'], 'pending');
      expect(retained?['key'], originalCommands.single['key']);
      details['quantity'] = '999';
      await expectLater(
        workspace.checkout('b', request),
        throwsA(isA<MobileSyncException>()),
      );
      await expectLater(
        commands.submit(
          type: MobileBranchCommandType.expiredWriteOff,
          branch: 'b',
          location: 'loc',
          details: details,
        ),
        throwsA(isA<MobileSyncException>()),
      );
      mode = 'rejected';
      expect((await commands.retry()).accepted, isFalse);
      expect((await commands.pending())?['status'], 'rejected');
      mode = 'accepted';
      expect((await commands.retry()).serverId, 'server-write-off');
      expect(await commands.pending(), isNull);
      expect(originalCommands, hasLength(3));
      expect(originalCommands[1], originalCommands.first);
      expect(originalCommands[2], originalCommands.first);
      expect(originalCommands.first['payload'], containsPair('quantity', '2'));
      // A confirmed write-off invalidates the previous cached stock.
      await expectLater(
        workspace.checkout('b', request),
        throwsA(isA<MobileSyncException>()),
      );
      for (final change in [
        {'purpose': 'mobile_branch_offline'},
        {'session_version': 3},
        {'offline_session_sha256': 'wrong'},
        {'device_key_fingerprint': 'wrong'},
        {'entitlement_version': 2},
        {'expires_at': now + 901},
        {
          'location_ids': ['foreign'],
        },
        {
          'permissions': ['users.manage'],
        },
      ]) {
        await expectLater(
          branchVerifier.verify(
            token: await sign({...claims, ...change}),
            registration: valid,
            scope: scope,
            now: clock,
            lastSeen: clock,
          ),
          throwsFormatException,
        );
      }
      await registrations.save(valid);
      await expectLater(grants.authorize(), throwsFormatException);
      await expectLater(grants.installCurrentReleased(), throwsFormatException);
      await registrations.save(withAuthority);
      clock = clock.add(const Duration(minutes: 15));
      await expectLater(grants.authorize(), throwsFormatException);
      clock = clock.subtract(const Duration(minutes: 15));
      await verifier.markDenied(valid);
      await expectLater(grants.authorize(), throwsFormatException);
      await expectLater(
        verifier.verifyRegistration(valid, requireOffline: true),
        throwsFormatException,
      );
      await store.delete(
        'darmaltoon.released-mobile.denied.tenant-a.activation-a',
      );
      await store.delete('darmaltoon.released-mobile.key.v2.device-a');
      await expectLater(
        verifier.verifyRegistration(valid, requireOffline: true),
        throwsFormatException,
      );
    },
  );

  test('released authority rejects LAN, lookalike hosts and non-HTTPS', () {
    expect(
      ReleasedMobileProtocol.isAuthority(
        Uri.parse('https://darmaltoon.com/api/v2'),
      ),
      isTrue,
    );
    for (final url in [
      'http://darmaltoon.com',
      'https://darmaltoon.com.example.test',
      'https://user@darmaltoon.com',
      'https://darmaltoon.com:8443',
      'https://192.168.1.1',
    ]) {
      expect(ReleasedMobileProtocol.isAuthority(Uri.parse(url)), isFalse);
    }
  });
}
