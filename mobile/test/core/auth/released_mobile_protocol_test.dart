import 'dart:io';
import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/auth/mobile_registration_repository.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_grant_store.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/branches/mobile_offline_branch_grant.dart';
import 'package:businessos_pharmacy/core/licensing/released_mobile_protocol.dart';
import 'package:businessos_pharmacy/core/storage/secure_store.dart';
import 'package:cryptography/cryptography.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_session.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_transfer_queue.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_sales_workspace.dart';
import 'package:businessos_pharmacy/core/database/pharmacy_database.dart';
import 'package:businessos_pharmacy/core/database/local_database_scope.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:businessos_pharmacy/features/pos/domain/offline_pos_models.dart';
import 'package:drift/native.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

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
        return 'v1.' + _url(bytes) + '.' + _url(sig.bytes);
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
        'permissions': ['pos.sell', 'transfers.dispatch'],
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
        'permissions': ['pos.sell', 'transfers.dispatch'],
        'entitlement_sha256': _hex(
          (await Sha256().hash(utf8.encode(lease))).bytes,
        ),
        'expires_at': now + 3600,
      });
      MobileRegistration registration({
        String user = '7',
        List<String> permissions = const ['pos.sell', 'transfers.dispatch'],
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
        'permissions': ['pos.sell', 'transfers.dispatch'],
        'branch_ids': ['01J00000000000000000000001'],
        'location_ids': ['01J00000000000000000000002'],
        'branches': [
          {'id': '01J00000000000000000000001', 'name': 'Branch'},
        ],
        'locations': [
          {
            'id': '01J00000000000000000000002',
            'branch_id': '01J00000000000000000000001',
            'name': 'Stock',
          },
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
        'branch_ids': ['01J00000000000000000000001'],
        'location_ids': ['01J00000000000000000000002'],
        'permissions': ['pos.sell', 'transfers.dispatch'],
        'locations': [
          {
            'id': '01J00000000000000000000002',
            'branch_id': '01J00000000000000000000001',
          },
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
      const branch = '01J00000000000000000000001';
      const location = '01J00000000000000000000002';
      final dir = await Directory.systemTemp.createTemp(
        'released-branch-sales-',
      );
      addTearDown(() => dir.delete(recursive: true));
      final stamp = clock.toIso8601String();
      var pushes = 0;
      String? actionKey;
      var transferAttempts = 0;
      var foreign = false;
      final client = MockClient((request) async {
        expect(request.headers['x-darmaltoon-branch-scope'], revision);
        expect(request.url.host, 'darmaltoon.com');
        if (request.url.path.endsWith('/dispatch')) {
          transferAttempts++;
          final key = jsonDecode(request.body)['action_key'] as String;
          actionKey ??= key;
          expect(key, actionKey);
          if (transferAttempts == 1)
            return http.Response(jsonEncode({'message': 'temporary'}), 503);
          return http.Response(
            jsonEncode({
              'data': {
                'id': '01J00000000000000000000003',
                'status': 'in_transit',
                'branch_id': branch,
                'scope_revision': revision,
              },
            }),
            200,
          );
        }
        if (request.url.path.endsWith('/sync/push')) {
          pushes++;
          final event =
              (jsonDecode(request.body)['events'] as List).single as Map;
          expect(event['payload']['stock_location_id'], location);
          return http.Response(
            jsonEncode({
              'data': {
                'results': [
                  {
                    'idempotency_key': event['idempotency_key'],
                    'status': 'accepted',
                    'server_id': 'server-sale',
                  },
                ],
              },
            }),
            200,
          );
        }
        final stream = request.url.pathSegments.last;
        final rows = switch (stream) {
          'medicines' => [
            {
              'id': 'm',
              'brand_name': 'Medicine',
              'is_active': true,
              'prescription_required': false,
              'server_updated_at': stamp,
            },
          ],
          'stock_locations' => [
            {
              'id': location,
              'branch_id': branch,
              'code': 'MAIN',
              'name': 'Stock',
              'is_active': true,
              'server_updated_at': stamp,
            },
          ],
          'inventory' => [
            {
              'id': 'batch',
              'branch_id': branch,
              'stock_location_id': foreign ? 'foreign' : location,
              'medicine_id': 'm',
              'batch_number': 'LOT',
              'available_quantity': '10',
              'sale_price': '5',
              'purchase_cost': '2',
              'server_updated_at': stamp,
            },
          ],
          _ => <Map<String, dynamic>>[],
        };
        return http.Response(
          jsonEncode({
            'data': {
              'scope_revision': revision,
              'protocol': 'branch_sync_v1',
              'stream': stream,
              'data': rows,
              'next_cursor': 'bs1.cGF5bG9hZA.$revision',
              'has_more': false,
            },
          }),
          200,
        );
      });
      addTearDown(client.close);
      final transport = HttpMobileSyncTransport(client);
      PharmacyDatabase open(LocalDatabaseScope scope) => PharmacyDatabase(
        NativeDatabase(File('${dir.path}/${scope.databaseName}.sqlite')),
      );
      final sessionWorkspace = MobileBranchSession(
        grants: grants,
        registrations: registrations,
        transport: transport,
        openDatabase: open,
      );
      await sessionWorkspace.initialize();
      expect(await sessionWorkspace.selected(), branch);
      await expectLater(
        sessionWorkspace.select('foreign'),
        throwsFormatException,
      );
      final salesWorkspace = MobileBranchSalesWorkspace(
        grants: grants,
        registrations: registrations,
        storage: store,
        transport: transport,
        openDatabase: open,
      );
      final saleRequest = OfflinePosCheckoutRequest(
        stockLocationId: location,
        cashierUserId: valid.userId,
        permissions: {'pos.sell'},
        lines: [
          const OfflinePosLineInput(
            medicineId: 'm',
            quantity: '1',
            unitPrice: '5',
          ),
        ],
        payments: [const OfflinePosPaymentInput(method: 'cash', amount: '5')],
      );
      await expectLater(
        salesWorkspace.checkout(branch, saleRequest),
        throwsA(isA<MobileSyncException>()),
      );
      await salesWorkspace.refreshStock(branch);
      expect(
        (await salesWorkspace.catalog(
          branch,
          location,
        )).single.availableQuantity.compact,
        '10',
      );
      final sale = await salesWorkspace.checkout(branch, saleRequest);
      expect(sale.total.compact, '5');
      expect(
        (await salesWorkspace.catalog(
          branch,
          location,
        )).single.availableQuantity.compact,
        '9',
      );
      foreign = true;
      await expectLater(
        salesWorkspace.refreshStock(branch),
        throwsA(isA<MobileSyncException>()),
      );
      foreign = false;
      expect(
        (await salesWorkspace.catalog(
          branch,
          location,
        )).single.availableQuantity.compact,
        '9',
      );
      expect(await salesWorkspace.reconcile(branch, includeLegacy: true), 1);
      expect(pushes, 1);
      expect(await salesWorkspace.reconcile(branch), 0);
      final queue = MobileBranchTransferQueue(grants, sessionWorkspace, store);
      await expectLater(
        queue.submit(branch, 'dispatch', {
          'lines': [],
        }, transferId: '01J00000000000000000000003'),
        throwsA(isA<MobileSyncException>()),
      );
      expect((await queue.pending())?['body']['action_key'], actionKey);
      await expectLater(
        queue.submit(branch, 'dispatch', {
          'lines': [],
        }, transferId: '01J00000000000000000000003'),
        throwsA(isA<MobileSyncException>()),
      );
      expect((await queue.retry())['status'], 'in_transit');
      expect(await queue.pending(), isNull);
      expect(transferAttempts, 2);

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
