import 'dart:convert';

import 'package:businessos_pharmacy/core/auth/mobile_registration.dart';
import 'package:businessos_pharmacy/core/branches/mobile_branch_scope.dart';
import 'package:businessos_pharmacy/core/sync/mobile_sync_transport.dart';
import 'package:businessos_pharmacy/core/sync/sync_models.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';

void main() {
  final user = MobileRegistration(
    tenantId: 'tenant',
    tenantName: 'Test',
    activationId: 'activation',
    accessToken: 'test-token',
    accessExpiresAt: DateTime(2030),
    leaseToken: 'lease',
    leaseExpiresAt: DateTime(2030),
    userId: '1',
    userName: 'Test',
    userEmail: 'test@example.invalid',
    cloudBaseUrl: 'https://tenant.darmaltoon.com',
    permissions: ['pos.sell', 'transfers.request'],
  );
  final revision = List.filled(64, 'a').join();
  Map<String, dynamic> data() => {
    'schema_version': 1,
    'tenant_id': 'tenant',
    'user_id': '1',
    'mode': 'assigned',
    'revision': revision,
    'enforcement': 'preview_only',
    'offline_authorized': false,
    'permissions': ['pos.sell', 'transfers.request'],
    'branch_ids': ['a'],
    'location_ids': ['loc-a'],
    'branches': [
      {'id': 'a', 'name': 'Branch A'},
    ],
    'locations': [
      {'id': 'loc-a', 'branch_id': 'a', 'name': 'Main'},
    ],
  };
  test(
    'scope checks exact identity, authorized membership and live permissions',
    () {
      final scope = MobileBranchScope.fromJson(data(), user);
      expect(scope.defaultBranchId, 'a');
      expect(scope.locationsFor('a'), {'loc-a'});
      expect(scope.hasCurrentPermissions(user), isTrue);
      expect(
        () => scope.locationsFor('b'),
        throwsA(isA<MobileSyncException>()),
      );
      for (final invalid in [
        {'tenant_id': 'other'},
        {'user_id': '2'},
        {'offline_authorized': true},
        {'revision': 'bad'},
        {'mode': 'unknown'},
        {
          'branch_ids': ['a', 'a'],
        },
        {
          'locations': [
            {'id': 'loc-a', 'branch_id': 'b', 'name': 'Foreign'},
          ],
        },
      ]) {
        expect(
          () => MobileBranchScope.fromJson({...data(), ...invalid}, user),
          throwsFormatException,
        );
      }
    },
  );

  test('scoped preview sends revision only to enrolled cloud and validates every row', () async {
    var requests = 0;
    var foreign = false;
    var nextCursor = 'bs1.cGF5bG9hZA.$revision';
    final client = MockClient((req) async {
      requests++;
      expect(req.url.host, 'tenant.darmaltoon.com');
      expect(req.headers['authorization'], 'Bearer test-token');
      if (req.url.path.endsWith('branch-scope')) {
        return http.Response(jsonEncode({'data': data()}), 200);
      }
      expect(req.headers['x-darmaltoon-branch-scope'], revision);
      expect(req.url.path, '/api/v1/mobile/sync/pull/inventory');
      return http.Response(
        jsonEncode({
          'data': {
            'scope_revision': revision,
            'protocol': 'branch_sync_v1',
            'stream': 'inventory',
            'data': [
              {
                'id': 'batch',
                'branch_id': 'a',
                'stock_location_id': foreign ? 'loc-b' : 'loc-a',
              },
            ],
            'next_cursor': nextCursor,
            'has_more': false,
          },
        }),
        200,
      );
    });
    addTearDown(client.close);
    final transport = HttpMobileSyncTransport(client);
    final scope = await transport.branchScope(registration: user);
    expect(
      (await transport.pullBranchPreview(
        registration: user,
        scope: scope,
        stream: 'inventory',
      )).data.length,
      1,
    );
    foreign = true;
    await expectLater(
      transport.pullBranchPreview(
        registration: user,
        scope: scope,
        stream: 'inventory',
      ),
      throwsA(isA<MobileSyncException>()),
    );
    await expectLater(
      transport.pullBranchPreview(
        registration: user,
        scope: scope,
        stream: 'inventory',
        cursor: 'legacy',
      ),
      throwsA(isA<MobileSyncException>()),
    );
    expect(requests, 3);
    foreign = false;
    nextCursor = 'bs1.payload.bad-signature';
    await expectLater(
      transport.pullBranchPreview(
        registration: user,
        scope: scope,
        stream: 'inventory',
      ),
      throwsA(isA<MobileSyncException>()),
    );
    await expectLater(
      transport.pullBranchPreview(
        registration: user,
        scope: scope,
        stream: 'inventory',
        cursor: 'bt1.1.$revision',
      ),
      throwsA(isA<MobileSyncException>()),
    );
    expect(requests, 4);
  });

  test(
    'scope change and missing protocol never fall back to unrestricted pull',
    () async {
      final scope = MobileBranchScope.fromJson(data(), user);
      var calls = 0;
      final client = MockClient((_) async {
        calls++;
        if (calls == 1) {
          return http.Response(
            '{"message":"Branch access changed","code":"branch_scope_changed"}',
            409,
          );
        }
        return http.Response(
          '{"data":{"stream":"inventory","data":[],"next_cursor":null,"has_more":false}}',
          200,
        );
      });
      addTearDown(client.close);
      final transport = HttpMobileSyncTransport(client);
      for (var i = 0; i < 2; i++) {
        await expectLater(
          transport.pullBranchPreview(
            registration: user,
            scope: scope,
            stream: 'inventory',
          ),
          throwsA(isA<MobileSyncException>()),
        );
      }
      expect(calls, 2);
    },
  );

  test('transfer previews require one authorized endpoint and separate signed cursor', () {
    final scope = MobileBranchScope.fromJson(data(), user);
    scope.assertPage('branch_transfers', [
      {
        'id': 't',
        'source_location_id': 'loc-a',
        'destination_location_id': 'loc-b',
      },
    ]);
    expect(
      () => scope.assertPage('branch_transfers', [
        {
          'id': 't',
          'source_location_id': 'loc-b',
          'destination_location_id': 'loc-c',
        },
      ]),
      throwsA(isA<MobileSyncException>()),
    );
  });
}
