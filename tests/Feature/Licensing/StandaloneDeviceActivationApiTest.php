<?php

namespace Tests\Feature\Licensing;

use App\Models\Branch;
use App\Models\BranchStockTransfer;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\LicenseActivation;
use App\Models\Medicine;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\ProductBatch;
use App\Models\PurchaseInvoice;
use App\Models\PurchaseOrder;
use App\Models\Role;
use App\Models\Sale;
use App\Models\SaleReturn;
use App\Models\StockLocation;
use App\Models\StockMovement;
use App\Models\Subscription;
use App\Models\Supplier;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Accounting\AccountingProvisioner;
use App\Services\Accounting\OperationalAccountingService;
use App\Services\Branches\ReleasedMobileBranchGrant;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Inventory\PostGoodsReceiptToInventory;
use App\Services\Inventory\StockMovementService;
use App\Services\Licensing\ConnectedWindowsActivationGrant;
use App\Services\Licensing\DevicePublicKey;
use App\Services\Licensing\HostedChannelAccess;
use App\Services\Licensing\HostedReleasedLicenseAuthority;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\ReleasedDeviceSupport;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Licensing\StandaloneDeviceActivationService;
use App\Services\Licensing\StandaloneInstallationAllocation;
use App\Services\Licensing\StandaloneV2Enrollment;
use App\Services\Mobile\MobileGoodsReceiptService;
use App\Services\Settings\PharmacySettings;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedCentralRolloutReservation;
use App\Services\Subscriptions\HostedCentralWriteHoldRehearsal;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutApprovalLedger;
use App\Services\Subscriptions\HostedRolloutPhase;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\HostedRolloutStoreObservation;
use App\Services\Subscriptions\HostedTenantFenceReservation;
use App\Services\Subscriptions\HostedTenantShadowInstaller;
use App\Services\Subscriptions\HostedTenantWriteHoldRehearsal;
use App\Services\Subscriptions\HostedUserQuotaWriter;
use Brick\Math\BigDecimal;
use DateTimeImmutable;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

final class StandaloneDeviceActivationApiTest extends TestCase
{
    public function test_opt_in_windows_activation_requires_current_release_and_proof_and_retries_without_duplicate_devices(): void
    {
        // This protocol requires genuinely committed state, not the outer
        // RefreshDatabase transaction. Use a fresh disposable SQLite database.
        self::assertTrue(app()->environment('testing'));
        config([
            'database.connections.central.driver' => 'sqlite',
            'database.connections.central.database' => ':memory:',
            'database.connections.central.url' => null,
        ]);
        DB::purge('central');
        self::assertSame(':memory:', DB::connection('central')->getDatabaseName());
        $this->artisan('migrate:fresh', ['--database' => 'central', '--force' => true])->assertExitCode(0);
        $signing = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($signing)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($signing)),
        ]);
        $tenant = $this->createTenant(['slug' => 'standalone-fixture']);
        $plan = Plan::query()->create([
            'name' => 'Legacy plan', 'code' => 'LEGACY-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 1, 'max_windows_devices' => 1, 'max_branches' => 1,
            'offline_grace_days' => 7, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $subscription = Subscription::query()->create([
            'business_id' => $tenant->business->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'auto_renew' => false,
        ]);
        $key = app(LicenseKeyService::class)->rotate($subscription);
        $device = sodium_crypto_sign_keypair();
        $request = [
            'license_key' => $key,
            'device_id' => '11111111-1111-4111-8111-111111111111',
            'key_algorithm' => 'ed25519',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($device)),
        ];
        $challengePath = '/api/v2/desktop/activation/challenge';
        $completePath = '/api/v2/desktop/activation/complete';
        $this->postJson($challengePath, $request)->assertNotFound();
        config(['license_standalone_activation.enabled' => true]);
        $this->postJson($challengePath, $request)->assertUnauthorized();
        $this->release($tenant, $subscription);
        config(['license_standalone_activation.connected_windows_enabled' => true]);
        $this->postJson($challengePath, [...$request, 'mode' => 'connected'])->assertUnauthorized();

        $challenge = $this->postJson($challengePath, $request)->assertOk()->json('data');
        $complete = [
            ...$request,
            'challenge_token' => $challenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($challenge['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ];
        $this->postJson($completePath, array_replace($complete, ['signature' => base64_encode(str_repeat('x', 64))]))->assertUnauthorized();
        $this->assertDatabaseCount('license_activations', 0, 'central');
        $this->assertDatabaseCount('license_device_keys', 0, 'central');
        $response = $this->postJson($completePath, $complete)->assertOk()->json('data');
        $claims = app(SignedTokenVerifier::class)->verify($response['entitlement_token'], purpose: 'license_entitlements');
        self::assertSame('desktop_only', $claims['policy']['edition']);
        self::assertFalse($claims['policy']['desktop_cloud_sync']);
        self::assertSame(3600, $claims['expires_at'] - $claims['issued_at']);
        self::assertSame($request['device_id'], $claims['device_id']);
        $allocation = $claims['offline_allocation'];
        self::assertSame($claims['policy']['max_active_users'], $allocation['max_active_users']);
        self::assertSame($claims['policy']['max_branches'], $allocation['max_branches']);
        self::assertSame($claims['policy']['max_lan_terminals'], $allocation['max_lan_terminals']);
        $this->assertDatabaseCount('standalone_installation_allocations', 1, 'central');
        self::assertSame($allocation['id'], DB::connection('central')->table('standalone_installation_allocations')->value('id'));
        $grant = app(SignedTokenVerifier::class)->verify($response['setup_grant'], purpose: StandaloneV2Enrollment::GRANT_PURPOSE);
        self::assertSame($response['setup_grant_id'], $grant['grant_id']);
        self::assertSame(hash('sha256', $response['entitlement_token']), $grant['entitlement_sha256']);
        self::assertNull($response['setup_confirmation']);
        $this->assertDatabaseCount('license_activations', 1, 'central');
        $this->assertDatabaseCount('license_device_keys', 1, 'central');
        $this->postJson($completePath, $complete)->assertUnauthorized();

        $other = sodium_crypto_sign_keypair();
        $this->postJson($challengePath, array_replace($request, [
            'public_key' => base64_encode(sodium_crypto_sign_publickey($other)),
        ]))->assertUnauthorized();
        $this->postJson($challengePath, array_replace($request, [
            'device_id' => '22222222-2222-4222-8222-222222222222',
        ]))->assertUnauthorized();

        $retry = $this->postJson($challengePath, $request)->assertOk()->json('data');
        $this->postJson($completePath, [
            ...$request,
            'challenge_token' => $retry['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($retry['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ])->assertOk()->assertJsonPath('data.activation_id', $response['activation_id'])
            ->assertJsonPath('data.setup_grant_id', $response['setup_grant_id']);
        $this->assertDatabaseCount('license_activations', 1, 'central');
        $this->assertDatabaseCount('license_device_keys', 1, 'central');

        $refreshInput = ['entitlement_token' => $response['entitlement_token'], 'device_id' => $request['device_id']];
        $refreshPath = '/api/v2/desktop/activation/refresh/challenge';
        $refreshComplete = '/api/v2/desktop/activation/refresh/complete';
        $refresh = $this->postJson($refreshPath, $refreshInput)->assertOk()->json('data');
        $proof = [
            ...$refreshInput,
            'challenge_token' => $refresh['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($refresh['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ];
        $this->postJson($refreshComplete, array_replace($proof, ['signature' => base64_encode(str_repeat('x', 64))]))->assertUnauthorized();
        $this->postJson($refreshComplete, $proof)->assertOk()->assertJsonPath('data.activation_id', $response['activation_id']);
        $this->postJson($refreshComplete, $proof)->assertUnauthorized();
        $this->assertDatabaseCount('license_activations', 1, 'central');
        $this->assertDatabaseCount('license_device_keys', 1, 'central');

        $confirmPath = '/api/v2/desktop/activation/setup/confirm';
        $databaseId = '33333333-3333-4333-8333-333333333333';
        $confirm = [
            ...$refreshInput, 'grant_id' => $response['setup_grant_id'], 'database_id' => $databaseId,
            'signature' => base64_encode(sodium_crypto_sign_detached(
                StandaloneV2Enrollment::confirmationPayload($response['entitlement_token'], $response['setup_grant_id'], $databaseId),
                sodium_crypto_sign_secretkey($device),
            )),
        ];
        $this->postJson($confirmPath, array_replace($confirm, ['signature' => base64_encode(str_repeat('x', 64))]))->assertUnauthorized();
        self::assertNull(DB::connection('central')->table(StandaloneV2Enrollment::TABLE)->value('database_id'));
        $confirmation = $this->postJson($confirmPath, $confirm)->assertOk()->assertJsonPath('data.setup_grant', null)->json('data.setup_confirmation');
        $confirmed = app(SignedTokenVerifier::class)->verify($confirmation, purpose: StandaloneV2Enrollment::CONFIRMATION_PURPOSE);
        self::assertSame($databaseId, $confirmed['database_id']);
        $this->postJson($confirmPath, $confirm)->assertOk()->assertJsonPath('data.setup_grant_id', $response['setup_grant_id']);
        $differentDatabase = '44444444-4444-4444-8444-444444444444';
        $this->postJson($confirmPath, array_replace($confirm, [
            'database_id' => $differentDatabase,
            'signature' => base64_encode(sodium_crypto_sign_detached(
                StandaloneV2Enrollment::confirmationPayload($response['entitlement_token'], $response['setup_grant_id'], $differentDatabase),
                sodium_crypto_sign_secretkey($device),
            )),
        ]))->assertUnauthorized();
        self::assertSame($databaseId, DB::connection('central')->table(StandaloneV2Enrollment::TABLE)->value('database_id'));
        $newChallenge = $this->postJson($refreshPath, $refreshInput)->assertOk()->json('data');
        $this->postJson($refreshComplete, [
            ...$refreshInput,
            'challenge_token' => $newChallenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($newChallenge['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ])->assertOk()->assertJsonPath('data.setup_grant', null)->assertJsonPath('data.setup_grant_id', $response['setup_grant_id']);
        $this->assertDatabaseCount(StandaloneV2Enrollment::TABLE, 1, 'central');

        $tenant->run(fn () => DB::connection('tenant')->table('tenant_entitlement_rehearsal_holds')->update(['released_confirmation_id' => null]));
        $this->postJson($challengePath, $request)->assertUnauthorized();
        $this->postJson($refreshPath, $refreshInput)->assertUnauthorized();

        // Restore the fixture release and exercise actual legacy bearer and
        // browser entry points. Neither may bypass Desktop Only.
        $tenant->run(function (): void {
            $db = DB::connection('tenant');
            $confirmation = $db->table('tenant_entitlement_publication_receipts')->value('confirmation_id');
            $db->table('tenant_entitlement_rehearsal_holds')->update(['released_confirmation_id' => $confirmation]);
        });
        $owner = $tenant->run(fn () => User::query()->create([
            'name' => 'Fixture Owner', 'email' => 'owner@fixture.test', 'password' => 'fixture-password',
            'is_active' => true,
        ]));
        $now = now()->getTimestamp();
        $old = app(OfflineLeaseSigner::class)->sign([
            'v' => 1, 'purpose' => 'desktop_access', 'tenant_id' => $tenant->id,
            'activation_id' => $response['activation_id'], 'device_id' => $request['device_id'],
            'user_id' => $owner->id, 'session_version' => 1,
            'issued_at' => $now, 'expires_at' => $now + 600,
        ]);
        $this->withToken($old)->getJson('/api/v1/desktop/sync/status')->assertUnauthorized();
        $this->withToken($old)->getJson('/api/v1/desktop/access')->assertUnauthorized();
        $this->withoutHeader('Authorization');

        $admin = PlatformAdmin::query()->create([
            'name' => 'Fixture support', 'email' => 'fixture-support@example.test',
            'password' => 'fixture-password', 'is_active' => true,
        ]);
        config(['entitlement_admin.enabled' => true, 'license_security.write_enabled' => true,
            'license_security.write_admin_ids' => [$admin->id]]);
        $replacement = '77777777-7777-4777-8777-777777777777';
        $replace = fn () => $tenant->run(fn () => app(HostedReleasedLicenseAuthority::class)->withCurrent(
            (string) $tenant->id, (string) $subscription->id, (string) $subscription->license->id,
            $subscription->license->version,
            fn ($active, $quotas, $subject, $central) => app(StandaloneInstallationAllocation::class)->replace(
                $central, $active, $allocation['id'], $replacement, $admin, 'hardware_replacement',
            ),
        ));
        app(ReleasedDeviceSupport::class)->revoke($subscription, $response['activation_id'], $admin, 'hardware_replacement');
        try {
            $replace();
            self::fail('A revoked installation still occupies its offline capacity.');
        } catch (AuthenticationException) {
            self::assertSame($request['device_id'], DB::connection('central')->table(StandaloneInstallationAllocation::TABLE)->value('device_id'));
        }
        $this->travel(8)->days();
        $new = $replace();
        self::assertSame($allocation, $new['allocation']);
        self::assertSame($replacement, DB::connection('central')->table(StandaloneInstallationAllocation::TABLE)->value('device_id'));
        self::assertNotSame($new['activation_key'], DB::connection('central')->table(StandaloneInstallationAllocation::TABLE)->value('activation_key_hash'));
        $this->assertDatabaseCount('license_activations', 1, 'central');
        $this->assertDatabaseCount(StandaloneV2Enrollment::TABLE, 1, 'central');
        self::assertSame($databaseId, DB::connection('central')->table(StandaloneV2Enrollment::TABLE)->value('database_id'));
        $this->postJson($refreshPath, $refreshInput)->assertUnauthorized();
        $replacementRequest = array_replace($request, [
            'license_key' => $new['activation_key'], 'device_id' => $replacement,
            'public_key' => base64_encode(sodium_crypto_sign_publickey($other)),
        ]);
        $replacementChallenge = $this->postJson($challengePath, $replacementRequest)->assertOk()->json('data');
        $this->postJson($completePath, [...$replacementRequest,
            'challenge_token' => $replacementChallenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($replacementChallenge['signing_payload'], sodium_crypto_sign_secretkey($other))),
        ])->assertOk();
        $this->assertDatabaseCount('license_activations', 2, 'central');
        $this->assertDatabaseCount(StandaloneInstallationAllocation::TABLE, 1, 'central');
        $this->travelBack();

        $this->onTenantDomain($tenant);
        $this->get('https://'.$this->tenantHost($tenant).'/login')->assertForbidden();
        $this->post('https://'.$this->tenantHost($tenant).'/login', [
            'email' => $owner->email, 'password' => 'fixture-password',
        ])->assertForbidden();
    }

    public function test_mobile_only_release_has_independent_platform_slots_proof_refresh_and_no_web_access(): void
    {
        self::assertTrue(app()->environment('testing'));
        config([
            'database.connections.central.driver' => 'sqlite',
            'database.connections.central.database' => ':memory:',
            'database.connections.central.url' => null,
        ]);
        DB::purge('central');
        self::assertSame(':memory:', DB::connection('central')->getDatabaseName());
        $this->artisan('migrate:fresh', ['--database' => 'central', '--force' => true])->assertExitCode(0);
        $server = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($server)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($server)),
        ]);
        $tenant = $this->createTenant(['slug' => 'mobile-release-fixture']);
        $plan = Plan::query()->create([
            'name' => 'Fixture', 'code' => 'MOBILE-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 3, 'max_windows_devices' => 1, 'max_branches' => 1,
            'offline_grace_days' => 7, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $subscription = Subscription::query()->create([
            'business_id' => $tenant->business->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'auto_renew' => false,
        ]);
        $key = app(LicenseKeyService::class)->rotate($subscription);
        $tenant->run(function () use ($tenant): void {
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);
            $owner = User::query()->create([
                'name' => 'Fixture Owner', 'email' => 'mobile-owner@fixture.test',
                'password' => 'fixture-password', 'is_active' => true,
            ]);
            $owner->roles()->sync([$roles['owner']->id]);
        });
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $medicineId = $tenant->run(function () use ($tenant, $location) {
            $owner = User::query()->where('email', 'mobile-owner@fixture.test')->sole();
            $medicine = Medicine::query()->create(['medicine_code' => 'RELEASED-ADJUSTMENT', 'brand_name' => 'Fixture medicine', 'sale_unit' => 'tablet']);
            $batch = ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
                'batch_number' => 'RELEASED-LOT', 'batch_key' => 'RELEASED-LOT', 'expires_at' => today()->addYear(),
                'status' => 'active', 'received_quantity' => 10, 'available_quantity' => 0, 'purchase_cost' => 4, 'sale_price' => 10,
            ]);
            app(StockMovementService::class)->record($batch, '10', 'receipt', 'test', 'released-seed', 'released:seed', $owner->id);
            app(PharmacySettings::class)->record($tenant)->update(['sales_policy' => ['allow_walk_in_total_override' => true]]);

            return $medicine->id;
        });
        $android = sodium_crypto_sign_keypair();
        $ios = sodium_crypto_sign_keypair();
        $input = [
            'license_key' => $key, 'platform' => 'android', 'device_id' => '11111111-1111-4111-8111-111111111111',
            'email' => 'mobile-owner@fixture.test', 'password' => 'fixture-password',
            'key_algorithm' => 'ed25519', 'public_key' => base64_encode(sodium_crypto_sign_publickey($android)),
        ];
        $challengePath = '/api/v2/mobile/activation/challenge';
        $completePath = '/api/v2/mobile/activation/complete';
        $this->postJson($challengePath, $input)->assertNotFound();
        config(['license_released_mobile.enabled' => true]);
        $this->postJson($challengePath, $input)->assertUnauthorized();
        // Establish an actual legacy session before the release.
        $legacy = $this->postJson('/api/v1/mobile/register', [
            ...$input, 'device_id' => '55555555-5555-4555-8555-555555555555',
        ])->assertOk()->json('data.access_token');
        $this->withToken($legacy)->getJson('/api/v1/mobile/sync/pull/medicines')->assertOk();
        // Release the legacy slot without destroying its audit history.
        LicenseActivation::query()->where('device_id', '55555555-5555-4555-8555-555555555555')->update(['revoked_at' => now()]);
        $this->withoutHeader('Authorization');

        $this->release($tenant, $subscription, EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'mobile_only',
            'web' => false, 'desktop' => false, 'mobile' => true, 'desktop_cloud_sync' => false,
            'max_active_users' => 2, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 1, 'max_ios_devices' => 1,
            'offline_verification_seconds' => 3600, 'features' => [],
        ]));
        $this->postJson($challengePath, array_replace($input, ['password' => 'incorrect']))->assertUnauthorized();
        $challenge = $this->postJson($challengePath, $input)->assertOk()->json('data');
        $proof = [
            ...$input, 'challenge_token' => $challenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($challenge['signing_payload'], sodium_crypto_sign_secretkey($android))),
        ];
        $this->postJson($completePath, array_replace($proof, ['signature' => base64_encode(str_repeat('x', 64))]))->assertUnauthorized();
        $registered = $this->postJson($completePath, $proof)->assertOk()->json('data');
        $claims = app(SignedTokenVerifier::class)->verify($registered['offline_lease']['token'], 'license_entitlements');
        self::assertSame('mobile_only', $claims['policy']['edition']);
        self::assertSame('android', $claims['platform']);
        self::assertSame(3600, $claims['expires_at'] - $claims['issued_at']);
        self::assertFalse($registered['native_walk_in_adjustment_v1']);
        $this->postJson($completePath, $proof)->assertUnauthorized();
        $this->postJson($challengePath, array_replace($input, ['device_id' => '22222222-2222-4222-8222-222222222222']))->assertUnauthorized();

        $iosInput = array_replace($input, [
            'platform' => 'ios', 'device_id' => '33333333-3333-4333-8333-333333333333',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($ios)),
        ]);
        $iosChallenge = $this->postJson($challengePath, $iosInput)->assertOk()->json('data');
        $iosRegistered = $this->postJson($completePath, [
            ...$iosInput, 'challenge_token' => $iosChallenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($iosChallenge['signing_payload'], sodium_crypto_sign_secretkey($ios))),
        ])->assertOk()->json('data');
        self::assertSame('ios', app(SignedTokenVerifier::class)->verify($iosRegistered['offline_lease']['token'], 'license_entitlements')['platform']);
        $this->assertDatabaseCount('license_device_keys', 2, 'central');
        $this->withToken($registered['access_token'])->getJson('/api/v1/mobile/sync/pull/medicines')->assertOk();
        $this->withToken($registered['access_token'])->postJson('/api/v1/mobile/sync/push', [
            'events' => [['idempotency_key' => 'unsupported-fixture', 'event_type' => 'unsupported.fixture', 'payload' => ['fixture' => true]]],
        ])->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $this->withToken($iosRegistered['access_token'])->getJson('/api/v1/mobile/sync/pull/medicines')->assertOk();
        $this->withToken($registered['access_token'])->postJson('/api/v1/mobile/session/refresh')->assertUnauthorized();
        config(['pharmacy.branch_management.mobile_offline_grants' => true, 'pharmacy.branch_management.mobile_operations' => true, 'pharmacy.native_walk_in_adjustment_v1' => true]);
        $refreshInput = ['device_id' => $input['device_id']];
        $refresh = $this->withToken($registered['access_token'])->postJson('/api/v2/mobile/activation/refresh/challenge', $refreshInput)->assertOk()->json('data');
        $refreshProof = [
            ...$refreshInput, 'challenge_token' => $refresh['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($refresh['signing_payload'], sodium_crypto_sign_secretkey($android))),
        ];
        $this->postJson('/api/v2/mobile/activation/refresh/complete', array_replace($refreshProof, ['signature' => base64_encode(str_repeat('x', 64))]))->assertUnauthorized();
        $refreshed = $this->postJson('/api/v2/mobile/activation/refresh/complete', $refreshProof)->assertOk()->json('data');
        $this->postJson('/api/v2/mobile/activation/refresh/complete', $refreshProof)->assertUnauthorized();
        $this->withToken($refreshed['access_token'])->getJson('/api/v1/mobile/sync/pull/medicines')->assertOk();
        self::assertTrue($refreshed['native_walk_in_adjustment_v1']);
        self::assertTrue($refreshed['allow_walk_in_total_override']);
        $grant = app(SignedTokenVerifier::class)->verify($refreshed['branch_authority']['token'], ReleasedMobileBranchGrant::PURPOSE);
        self::assertContains($location->id, $grant['location_ids']);
        self::assertContains('pos.price_override', $grant['permissions']);
        $this->withHeader('X-Darmaltoon-Branch-Scope', $grant['revision']);
        $eventKey = 'sale:released-adjustment:completed';
        $event = ['event_type' => 'sale.walk_in_adjusted.v1', 'idempotency_key' => $eventKey, 'payload' => [
            'idempotency_key' => $eventKey, 'cashier_user_id' => $grant['user_id'], 'stock_location_id' => $location->id,
            'business_date' => $refreshed['business_date'],
            'lines' => [['medicine_id' => $medicineId, 'quantity' => '2', 'original_line_total' => '20', 'adjusted_line_total' => '25']],
            'payments' => [['method' => 'cash', 'amount' => '25']],
            'walk_in_adjustment_v1' => ['original_total' => '20', 'target_total' => '25'],
        ]];
        $post = fn (array $event) => $this->postJson('/api/v1/mobile/sync/push', ['events' => [$event]])->assertOk();
        config(['pharmacy.native_walk_in_adjustment_v1' => false]);
        $post($event)->assertJsonPath('data.results.0.status', 'rejected');
        config(['pharmacy.native_walk_in_adjustment_v1' => true]);
        $saleId = $post($event)->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $post($event)->assertJsonPath('data.results.0.server_id', $saleId);
        $changed = $event;
        $changed['payload']['walk_in_adjustment_v1']['target_total'] = '26';
        $post($changed)->assertJsonPath('data.results.0.status', 'rejected');
        $tenant->run(function () use ($saleId, $eventKey): void {
            self::assertSame('25.0000', Sale::query()->findOrFail($saleId)->grand_total);
            self::assertSame(1, Sale::query()->where('idempotency_key', $eventKey)->count());
            self::assertSame('8.0000', ProductBatch::query()->where('batch_key', 'RELEASED-LOT')->sole()->available_quantity);
        });
        $this->withoutHeader('X-Darmaltoon-Branch-Scope');
        $tenant->run(fn () => User::query()->where('email', $input['email'])->update(['is_active' => false]));
        $this->getJson('/api/v1/mobile/sync/pull/medicines')->assertUnauthorized();
        $this->postJson('/api/v1/mobile/sync/push', [
            'events' => [['idempotency_key' => 'inactive-fixture', 'event_type' => 'unsupported.fixture', 'payload' => ['fixture' => true]]],
        ])->assertUnauthorized();
        $this->withoutHeader('Authorization');
        $this->onTenantDomain($tenant);
        $this->get('https://'.$this->tenantHost($tenant).'/login')->assertForbidden();
    }

    public function test_released_web_mutations_share_quota_and_roll_back_rejected_responses(): void
    {
        self::assertTrue(app()->environment('testing'));
        config(['database.connections.central.driver' => 'sqlite', 'database.connections.central.database' => ':memory:',
            'database.connections.central.url' => null]);
        DB::purge('central');
        self::assertSame(':memory:', DB::connection('central')->getDatabaseName());
        $this->artisan('migrate:fresh', ['--database' => 'central', '--force' => true])->assertExitCode(0);
        $tenant = $this->createTenant(['slug' => 'web-quota-release-fixture']);
        $plan = Plan::query()->create([
            'name' => 'Web fixture', 'code' => 'WEB-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 0, 'max_windows_devices' => 0, 'max_branches' => 1,
            'offline_grace_days' => 0, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $subscription = Subscription::query()->create(['business_id' => $tenant->business->id, 'plan_id' => $plan->id,
            'status' => 'active', 'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'auto_renew' => false]);
        app(LicenseKeyService::class)->rotate($subscription);
        app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'web-owner@example.test', 'fixture-password');
        $this->release($tenant, $subscription, EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'web_only',
            'web' => true, 'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_active_users' => 2, 'max_branches' => 1, 'max_windows_devices' => 0,
            'max_lan_terminals' => 0, 'max_android_devices' => 0, 'max_ios_devices' => 0,
            'offline_verification_seconds' => 0, 'features' => [],
        ]));
        config(['license_channel_access.enabled' => true, 'tenant_quotas.enabled' => false]);
        $tenant->run(function (): void {
            $access = app(HostedChannelAccess::class);
            $users = app(HostedUserQuotaWriter::class);
            $role = Role::query()->where('code', 'cashier')->firstOrFail();
            $create = fn ($email) => $users->create([
                'name' => 'Fixture', 'email' => $email, 'password' => 'fixture-password', 'is_active' => true,
            ], [$role->id]);
            $response = $access->mutateWeb(function () use ($create) {
                $create('rollback@example.test');

                return response('Rejected', 409);
            });
            self::assertSame(409, $response->getStatusCode());
            self::assertSame(1, User::query()->count());
            $access->mutateWeb(function () use ($create) {
                $create('cashier@example.test');

                return response('Saved');
            });
            self::assertSame(2, User::query()->count());
            try {
                $access->mutateWeb(function () use ($create) {
                    $create('over-quota@example.test');

                    return response('Saved');
                });
                self::fail('The released quota must apply even if the legacy quota flag is off.');
            } catch (ValidationException) {
                self::assertSame(2, User::query()->count());
            }
            self::assertSame(0, DB::connection('central')->transactionLevel());
            self::assertSame(0, DB::connection('tenant')->transactionLevel());
        });
    }

    public function test_connected_windows_activation_is_independently_gated_and_never_grants_standalone_setup(): void
    {
        // This protocol requires genuinely committed state, not the outer
        // RefreshDatabase transaction. Use a fresh disposable SQLite database.
        self::assertTrue(app()->environment('testing'));
        config([
            'database.connections.central.driver' => 'sqlite',
            'database.connections.central.database' => ':memory:',
            'database.connections.central.url' => null,
        ]);
        DB::purge('central');
        self::assertSame(':memory:', DB::connection('central')->getDatabaseName());
        $this->artisan('migrate:fresh', ['--database' => 'central', '--force' => true])->assertExitCode(0);
        $signing = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($signing)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($signing)),
        ]);
        $tenant = $this->createTenant(['slug' => 'connected-windows-fixture']);
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $plan = Plan::query()->create([
            'name' => 'Legacy plan', 'code' => 'CONNECTED-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 1, 'max_windows_devices' => 1, 'max_branches' => 2,
            'offline_grace_days' => 7, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $subscription = Subscription::query()->create([
            'business_id' => $tenant->business->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'auto_renew' => false,
        ]);
        $key = app(LicenseKeyService::class)->rotate($subscription);
        $this->release($tenant, $subscription, EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'all_in_one',
            'web' => true, 'desktop' => true, 'mobile' => true, 'desktop_cloud_sync' => true,
            'max_active_users' => 2, 'max_branches' => 2, 'max_windows_devices' => 1,
            'max_lan_terminals' => 0, 'max_android_devices' => 1, 'max_ios_devices' => 1,
            'offline_verification_seconds' => 3600, 'features' => [],
        ]));
        $device = sodium_crypto_sign_keypair();
        $input = [
            'license_key' => $key,
            'mode' => 'connected',
            'device_id' => '11111111-1111-4111-8111-111111111111',
            'key_algorithm' => 'ed25519',
            'public_key' => base64_encode(sodium_crypto_sign_publickey($device)),
        ];
        config(['license_standalone_activation.enabled' => true]);
        $challengePath = '/api/v2/desktop/activation/challenge';
        $this->postJson($challengePath, $input)->assertUnauthorized();
        config(['license_standalone_activation.connected_windows_enabled' => true]);
        $this->postJson($challengePath, array_replace($input, ['mode' => 'standalone']))->assertUnauthorized();
        $challenge = $this->postJson($challengePath, $input)->assertOk()->json('data');
        $proof = [
            ...$input,
            'challenge_token' => $challenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($challenge['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ];
        $this->postJson('/api/v2/desktop/activation/complete', array_replace($proof, ['mode' => 'standalone']))->assertUnauthorized();
        $this->assertDatabaseCount('license_activations', 0, 'central');
        $result = $this->postJson('/api/v2/desktop/activation/complete', $proof)->assertOk()
            ->assertJsonMissingPath('data.setup_grant')->json('data');
        $claims = app(SignedTokenVerifier::class)->verify($result['entitlement_token'], purpose: 'license_entitlements');
        self::assertSame('all_in_one', $claims['policy']['edition']);
        self::assertTrue($claims['policy']['desktop_cloud_sync']);
        self::assertArrayNotHasKey('offline_allocation', $claims);
        $this->assertDatabaseCount(StandaloneV2Enrollment::TABLE, 0, 'central');
        $this->assertDatabaseCount(StandaloneInstallationAllocation::TABLE, 0, 'central');
        $this->assertDatabaseCount('license_activations', 1, 'central');

        $refreshInput = ['entitlement_token' => $result['entitlement_token'], 'device_id' => $input['device_id']];
        $this->postJson('/api/v2/desktop/activation/setup/confirm', [
            ...$refreshInput,
            'grant_id' => (string) Str::ulid(),
            'database_id' => (string) Str::uuid(),
            'signature' => $proof['signature'],
        ])->assertUnauthorized();
        $refreshPath = '/api/v2/desktop/activation/refresh/challenge';
        $renewal = $this->postJson($refreshPath, $refreshInput)->assertOk()->json('data');
        $this->postJson('/api/v2/desktop/activation/refresh/complete', [
            ...$refreshInput,
            'challenge_token' => $renewal['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($renewal['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ])->assertOk()->assertJsonMissingPath('data.setup_grant')
            ->assertJsonPath('data.activation_id', $result['activation_id']);
        $owner = $tenant->run(fn () => User::query()->create([
            'name' => 'Fixture Owner', 'email' => 'desktop-owner@fixture.test',
            'password' => 'fixture-password', 'is_active' => true,
        ]));
        $sessionInput = [...$refreshInput, 'email' => $owner->email];
        $sessionChallengePath = '/api/v2/desktop/session/challenge';
        $sessionLoginPath = '/api/v2/desktop/session/login';
        $sessionChallenge = fn () => $this->postJson($sessionChallengePath, $sessionInput)->assertOk()->json('data');
        $signForLogin = fn (array $challenge): array => [
            ...$sessionInput,
            'password' => 'fixture-password',
            'challenge_token' => $challenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($challenge['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ];
        $sessionProof = $signForLogin($sessionChallenge());
        $this->postJson($sessionLoginPath, array_replace($sessionProof, ['email' => 'different@fixture.test']))->assertUnauthorized();
        $session = $this->postJson($sessionLoginPath, $sessionProof)->assertOk()->json('data');
        $access = app(SignedTokenVerifier::class)->verify($session['access_token'], 'connected_windows_session');
        self::assertSame($result['activation_id'], $access['activation_id']);
        self::assertSame($claims['device_key_fingerprint'], $access['device_key_fingerprint']);
        self::assertSame((int) $owner->id, $access['user_id']);
        $storedSession = LicenseActivation::query()->findOrFail($result['activation_id']);
        self::assertSame($access['issued_at'], $storedSession->session_issued_at->getTimestamp());
        self::assertSame($access['expires_at'], $storedSession->session_expires_at->getTimestamp());
        self::assertLessThanOrEqual(900, $access['expires_at'] - $access['issued_at']);
        self::assertLessThanOrEqual($claims['expires_at'], $access['expires_at']);
        $this->postJson($sessionLoginPath, $sessionProof)->assertUnauthorized();
        // A released enrollment session must not become a legacy bearer session.
        $headers = ['Authorization' => 'Bearer '.$session['access_token']];
        $this->getJson('/api/v1/desktop/sync/status', $headers)->assertUnauthorized();
        $this->getJson('/api/v1/desktop/access/branch-scope', $headers)->assertUnauthorized();
        $this->getJson('/api/v1/desktop/sync/pull/medicines', $headers)->assertUnauthorized();
        $this->postJson('/api/v1/desktop/sync/push', ['events' => [[
            'idempotency_key' => 'released-windows-denied', 'event_type' => 'sale.walk_in_adjusted.v1',
            'payload' => ['idempotency_key' => 'released-windows-denied', 'walk_in_adjustment_v1' => ['original_total' => '20', 'target_total' => '25']],
        ]]], $headers)->assertUnauthorized();
        $tenant->run(fn () => self::assertSame(0, Sale::query()->count()));

        $authority = app(StandaloneDeviceActivationService::class);
        $this->assertDatabaseHas('license_activations', [
            'id' => $result['activation_id'], 'current_user_id' => $owner->id,
            'session_version' => $access['session_version'],
        ], 'central');
        self::assertSame((int) $owner->id, $authority->withConnectedOperationalSession(
            $session['access_token'], fn (Tenant $tenant, LicenseActivation $activation, User $user): int => (int) $user->id,
        ));
        $replacement = $this->postJson($sessionLoginPath, $signForLogin($sessionChallenge()))->assertOk()->json('data');
        $replacementAccess = app(SignedTokenVerifier::class)->verify($replacement['access_token'], 'connected_windows_session');
        self::assertSame($access['session_version'] + 1, $replacementAccess['session_version']);
        try {
            $authority->withConnectedOperationalSession($session['access_token'], fn () => self::fail('Superseded session was accepted.'));
            self::fail('Superseded session must be denied.');
        } catch (AuthenticationException) {
            self::assertTrue(true);
        }
        self::assertSame((int) $owner->id, $authority->withConnectedOperationalSession(
            $replacement['access_token'], fn (Tenant $tenant, LicenseActivation $activation, User $user): int => (int) $user->id,
        ));
        $tenant->run(fn () => User::query()->whereKey($owner->id)->update(['is_active' => false]));
        try {
            $authority->withConnectedOperationalSession($replacement['access_token'], fn () => self::fail('Inactive user was accepted.'));
            self::fail('Inactive user must be denied.');
        } catch (AuthenticationException) {
            self::assertTrue(true);
        }
        $tenant->run(fn () => User::query()->whereKey($owner->id)->update(['is_active' => true]));

        $headers = ['Authorization' => 'Bearer '.$replacement['access_token']];
        $scopePath = '/api/v2/desktop/access/branch-scope';
        $pullPath = '/api/v2/desktop/sync/pull/branches';
        $this->getJson($scopePath, $headers)->assertNotFound();
        config(['license_standalone_activation.connected_windows_sync_enabled' => true]);
        $this->getJson($scopePath)->assertUnauthorized();
        $scope = $this->getJson($scopePath, $headers)->assertOk()->json('data');
        self::assertFalse($scope['offline_authorized']);
        $this->getJson($pullPath, $headers)->assertStatus(409)->assertJsonPath('code', 'branch_protocol_required');
        $this->getJson($pullPath, [...$headers, 'X-Darmaltoon-Branch-Scope' => str_repeat('0', 64)])
            ->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        $scoped = [...$headers, 'X-Darmaltoon-Branch-Scope' => $scope['revision']];
        $this->getJson($pullPath, $scoped)->assertOk()->assertJsonPath('data.scope_revision', $scope['revision']);
        $this->getJson('/api/v2/desktop/sync/pull/sales', $scoped)
            ->assertStatus(409)->assertJsonPath('code', 'branch_stream_denied');
        $this->postJson('/api/v2/desktop/sync/push', [
            'events' => [['idempotency_key' => 'fixture-unsupported', 'event_type' => 'medicine.upsert', 'payload' => ['name' => 'fixture']]],
        ], $scoped)->assertOk()->assertJsonPath('data.results.0.code', 'branch_event_not_supported');
        $this->getJson('/api/v1/desktop/sync/status', $headers)->assertUnauthorized();

        // Grant the fixture cashier permissions through the tenant's current RBAC.
        // Existing sessions must observe that change without trusting old scope revisions.
        $medicineId = $tenant->run(function () use ($tenant, $owner, $location) {
            $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);
            User::query()->findOrFail($owner->id)->roles()->sync([$roles['owner']->id]);
            $medicine = Medicine::query()->create(['medicine_code' => 'WINDOWS-SALE', 'brand_name' => 'Fixture medicine', 'sale_unit' => 'tablet']);
            $batch = ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
                'batch_number' => 'WINDOWS-LOT', 'batch_key' => 'WINDOWS-LOT', 'expires_at' => today()->addYear(),
                'status' => 'active', 'received_quantity' => 10, 'available_quantity' => 0, 'purchase_cost' => 4, 'sale_price' => 10,
            ]);
            app(StockMovementService::class)->record($batch, '10', 'receipt', 'test', 'windows-seed', 'windows:seed', $owner->id);

            return $medicine->id;
        });
        $this->getJson($pullPath, $scoped)->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        $freshScope = $this->getJson($scopePath, $headers)->assertOk()->json('data');
        self::assertContains('pos.sell', $freshScope['permissions']);
        self::assertContains($location->id, $freshScope['location_ids']);
        $freshHeaders = [...$headers, 'X-Darmaltoon-Branch-Scope' => $freshScope['revision']];
        $dashboardPath = '/api/v2/desktop/dashboard?branch_id='.$location->branch_id;
        $this->getJson($dashboardPath, $scoped)->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        $this->getJson('/api/v2/desktop/dashboard?branch_id='.(string) Str::ulid(), $freshHeaders)
            ->assertStatus(409)->assertJsonPath('code', 'branch_location_denied');
        $this->getJson($dashboardPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.branch_id', $location->branch_id)
            ->assertJsonPath('data.scope_revision', $freshScope['revision'])
            ->assertJsonPath('data.inventory.stocked_batches', 1)
            ->assertJsonPath('data.sales.completed_today', 0);
        $catalogPath = '/api/v2/desktop/pos/catalog?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&q=WINDOWS-SALE';
        $this->getJson($catalogPath, $scoped)->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        $this->getJson($catalogPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.checkout_protocol', 'connected_checkout_v2')
            ->assertJsonPath('data.items.0.code', 'WINDOWS-SALE')
            ->assertJsonCount(1, 'data.items')
            ->assertJsonMissingPath('data.items.0.purchase_cost');
        $this->getJson('/api/v2/desktop/pos/catalog?branch_id='.$location->branch_id.'&stock_location_id='.(string) Str::ulid().'&q=WINDOWS', $freshHeaders)
            ->assertForbidden();

        $eventKey = 'windows:fixture:sale';
        $saleEvent = ['event_type' => 'sale.completed', 'idempotency_key' => $eventKey, 'payload' => [
            'idempotency_key' => $eventKey, 'cashier_user_id' => $owner->id, 'stock_location_id' => $location->id,
            'lines' => [['medicine_id' => $medicineId, 'quantity' => '2']],
            'payments' => [['method' => 'cash', 'amount' => '20']],
        ]];
        $postSale = fn (array $event) => $this->postJson('/api/v2/desktop/sync/push', ['events' => [$event]], $freshHeaders);
        $postSale($saleEvent)->assertOk()->assertJsonPath('data.results.0.code', 'windows_sale_write_disabled');
        config(['license_standalone_activation.connected_windows_sale_write_enabled' => true]);
        $postSale($saleEvent)->assertUnauthorized();
        $proofHeaders = function (array $event) use ($freshHeaders, $device): array {
            $body = json_encode(['events' => [$event]], JSON_THROW_ON_ERROR);
            $challenge = $this->postJson('/api/v2/desktop/sync/push/challenge', [
                'body_sha256' => hash('sha256', $body),
            ], $freshHeaders)->assertOk()->json('data');

            return [
                ...$freshHeaders,
                'X-Darmaltoon-Operation-Challenge' => $challenge['challenge_token'],
                'X-Darmaltoon-Operation-Signature' => base64_encode(sodium_crypto_sign_detached($challenge['signing_payload'], sodium_crypto_sign_secretkey($device))),
            ];
        };
        $postSale = fn (array $event) => $this->postJson('/api/v2/desktop/sync/push', ['events' => [$event]], $proofHeaders($event));
        $originalProof = $proofHeaders($saleEvent);
        $changed = $saleEvent;
        $changed['payload']['lines'][0]['quantity'] = '3';
        $this->postJson('/api/v2/desktop/sync/push', ['events' => [$changed]], $originalProof)->assertUnauthorized();
        $wrongLocation = $saleEvent;
        $wrongLocation['payload']['stock_location_id'] = (string) Str::ulid();
        $postSale($wrongLocation)->assertOk()->assertJsonPath('data.results.0.code', 'branch_location_denied');
        $wrongCashier = $saleEvent;
        $wrongCashier['payload']['cashier_user_id'] = $owner->id + 100;
        $postSale($wrongCashier)->assertOk()->assertJsonPath('data.results.0.code', 'branch_identity_mismatch');
        $saleId = $this->postJson('/api/v2/desktop/sync/push', ['events' => [$saleEvent]], $originalProof)
            ->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $this->postJson('/api/v2/desktop/sync/push', ['events' => [$saleEvent]], $originalProof)->assertUnauthorized();
        $postSale($saleEvent)->assertOk()->assertJsonPath('data.results.0.server_id', $saleId);
        $wrongTotal = $saleEvent;
        $wrongTotal['idempotency_key'] = 'windows:fixture:wrong-total';
        $wrongTotal['payload']['idempotency_key'] = $wrongTotal['idempotency_key'];
        $wrongTotal['payload']['expected_checkout_total'] = '1';
        $wrongTotal['payload']['payments'] = [['method' => 'cash', 'amount' => '1']];
        $postSale($wrongTotal)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $this->getJson($dashboardPath, $freshHeaders)->assertOk()->assertJsonPath('data.sales.completed_today', 1);
        $tenant->run(function () use ($saleId, $eventKey): void {
            self::assertSame('20.0000', Sale::query()->findOrFail($saleId)->grand_total);
            self::assertSame(1, Sale::query()->where('idempotency_key', $eventKey)->count());
            self::assertSame('8.0000', ProductBatch::query()->where('batch_key', 'WINDOWS-LOT')->sole()->available_quantity);
        });
        $batchId = $tenant->run(fn () => ProductBatch::query()->where('batch_key', 'WINDOWS-LOT')->sole()->id);
        $adjustLocal = (string) Str::uuid();
        $adjustKey = 'inventory-adjustment:'.$adjustLocal.':posted';
        $adjustEvent = ['event_type' => 'inventory.adjusted', 'idempotency_key' => $adjustKey, 'payload' => [
            'protocol' => 'branch_inventory_adjustment_v1', 'tenant_id' => (string) $tenant->id,
            'actor_user_id' => (string) $owner->id, 'branch_id' => $location->branch_id,
            'stock_location_id' => $location->id, 'server_product_batch_id' => $batchId,
            'local_id' => $adjustLocal, 'database_instance_id' => (string) Str::uuid(),
            'original_payload_sha256' => str_repeat('a', 64), 'idempotency_key' => $adjustKey,
            'quantity_delta' => '-1', 'reason_code' => 'damage', 'reason' => 'Fixture adjustment',
        ]];
        $unsigned = fn (array $event) => $this->postJson('/api/v2/desktop/sync/push', ['events' => [$event]], $freshHeaders);
        $unsigned($adjustEvent)->assertOk()->assertJsonPath('data.results.0.code', 'windows_adjustment_write_disabled');
        config(['license_standalone_activation.connected_windows_adjustment_write_enabled' => true, 'pharmacy.branch_management.desktop_adjustment_sync' => true]);
        $unsigned($adjustEvent)->assertUnauthorized();
        $wrongBatch = $adjustEvent;
        $wrongBatch['payload']['server_product_batch_id'] = (string) Str::ulid();
        $postSale($wrongBatch)->assertOk()->assertJsonPath('data.results.0.code', 'branch_adjustment_batch_mismatch');
        $adjusted = $postSale($adjustEvent)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0');
        $receipt = app(SignedTokenVerifier::class)->verify($adjusted['acceptance_receipt'], 'desktop_branch_adjustment_acceptance');
        self::assertSame($adjusted['server_id'], $receipt['server_id']);
        self::assertSame($adjustKey, $receipt['idempotency_key']);
        $postSale($adjustEvent)->assertOk()->assertJsonPath('data.results.0.server_id', $adjusted['server_id']);
        $changedAdjustment = $adjustEvent;
        $changedAdjustment['payload']['quantity_delta'] = '-2';
        $postSale($changedAdjustment)->assertOk()->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict');
        $tenant->run(fn () => self::assertSame('7.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity));
        $onlineLocal = (string) Str::uuid();
        $onlineKey = 'connected-adjustment:'.$onlineLocal.':posted';
        $online = $adjustEvent;
        $online['idempotency_key'] = $onlineKey;
        $online['payload'] = array_replace($online['payload'], [
            'protocol' => 'connected_online_adjustment_v1', 'idempotency_key' => $onlineKey,
            'local_id' => $onlineLocal, 'journal_instance_id' => (string) Str::uuid(),
            'scope_revision' => $freshScope['revision'], 'expected_available' => '7.0000',
        ]);
        unset($online['payload']['database_instance_id']);
        $staleOnline = $online;
        $staleOnline['payload']['expected_available'] = '6.0000';
        $postSale($staleOnline)->assertOk()->assertJsonPath('data.results.0.code', 'branch_adjustment_stock_changed');
        $acceptedOnline = $postSale($online)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0');
        $onlineReceipt = app(SignedTokenVerifier::class)->verify($acceptedOnline['acceptance_receipt'], 'connected_online_adjustment_acceptance');
        self::assertSame($online['payload']['journal_instance_id'], $onlineReceipt['journal_instance_id']);
        self::assertArrayNotHasKey('database_instance_id', $onlineReceipt);
        $postSale($online)->assertOk()->assertJsonPath('data.results.0.server_id', $acceptedOnline['server_id']);
        $tenant->run(fn () => self::assertSame('6.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity));
        $purchaseKey = (string) Str::uuid();
        $purchase = ['event_type' => 'purchase.return.v1', 'idempotency_key' => $purchaseKey, 'payload' => [
            'idempotency_key' => $purchaseKey, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
            'location_id' => $location->id, 'invoice_id' => (string) Str::ulid(), 'supplier_id' => (string) Str::ulid(), 'batch_id' => $batchId,
        ]];
        $unsigned($purchase)->assertOk()->assertJsonPath('data.results.0.code', 'windows_purchase_write_disabled');
        config(['license_standalone_activation.connected_windows_purchase_write_enabled' => true,
            'pharmacy.native_desktop_purchase_commands' => true, 'pharmacy.native_purchase_return_v1' => true]);
        $unsigned($purchase)->assertUnauthorized();
        $postSale($purchase)->assertOk()->assertJsonPath('data.results.0.code', 'branch_reference_denied');

        // Build a genuine posted receipt and supplier journal, not an invented invoice balance.
        $createPurchaseSource = fn (string $suffix): array => $tenant->run(function () use ($owner, $location, $suffix): array {
            $day = app(DailyClosingService::class)->businessDate();
            $supplier = Supplier::query()->create(['code' => 'WINDOWS-PURCHASE-'.$suffix, 'name' => 'Fixture supplier']);
            $medicine = Medicine::query()->create([
                'medicine_code' => 'WINDOWS-PURCHASE-'.$suffix, 'brand_name' => 'Return fixture', 'purchase_unit' => 'tablet',
                'sale_unit' => 'tablet', 'units_per_purchase_unit' => 1,
            ]);
            $order = PurchaseOrder::query()->create([
                'supplier_id' => $supplier->id, 'stock_location_id' => $location->id,
                'number' => 'PO-WINDOWS-'.$suffix, 'status' => 'approved', 'order_date' => $day, 'currency' => 'AFN',
                'subtotal' => '50', 'discount_total' => '0', 'landed_cost_total' => '0',
                'grand_total' => '50', 'created_by' => $owner->id,
            ]);
            $line = $order->lines()->create([
                'medicine_id' => $medicine->id, 'description' => 'Return fixture', 'ordered_quantity' => '10',
                'received_quantity' => '0', 'unit_cost' => '5', 'discount_amount' => '0',
                'landed_cost_allocated' => '0', 'line_total' => '50',
            ]);
            $user = User::query()->findOrFail($owner->id);
            $receipt = app(MobileGoodsReceiptService::class)->capture($user, [
                'purchase_order_id' => $order->id, 'stock_location_id' => $location->id, 'received_at' => now()->toDateTimeString(),
                'lines' => [[
                    'purchase_order_line_id' => $line->id, 'received_quantity' => '10', 'bonus_quantity' => '0',
                    'batch_number' => 'WINDOWS-LOT-'.$suffix, 'expires_at' => today()->addYear()->toDateString(), 'unit_cost' => '5',
                ]],
            ], 'windows-fixture-receipt-'.$suffix);
            $posted = app(PostGoodsReceiptToInventory::class)->post($receipt, $location, $owner->id);
            $receiptLine = $posted->lines()->sole();
            $batch = ProductBatch::query()->where('goods_receipt_id', $posted->id)->sole();
            $invoice = PurchaseInvoice::query()->create([
                'supplier_id' => $supplier->id, 'purchase_order_id' => $order->id, 'goods_receipt_id' => $posted->id,
                'invoice_number' => 'PINV-WINDOWS-'.$suffix, 'invoice_date' => $day, 'due_date' => $day,
                'currency' => 'AFN', 'status' => 'open', 'subtotal' => '50', 'discount_total' => '0',
                'landed_cost_total' => '0', 'grand_total' => '50', 'paid_total' => '0', 'balance_due' => '50',
                'created_by' => $owner->id,
            ]);
            app(OperationalAccountingService::class)->postPurchaseInvoice($invoice);

            return ['order' => $order->id, 'invoice' => $invoice->id, 'supplier' => $supplier->id,
                'receipt_line' => $receiptLine->id, 'receipt' => $posted->id, 'batch' => $batch->id, 'day' => $day];
        });
        $source = $createPurchaseSource('RETURN');
        $stockPath = '/api/v2/desktop/stock/workspace?branch_id='.$location->branch_id.'&stock_location_id='.$location->id;
        $this->getJson($stockPath, $scoped)->assertStatus(409);
        $this->getJson($stockPath.'&q=PINV-WINDOWS-RETURN', $freshHeaders)->assertOk()
            ->assertJsonPath('data.invoices.0.id', $source['invoice'])
            ->assertJsonPath('data.stock_location_id', $location->id)
            ->assertJsonCount(1, 'data.invoices');
        $this->getJson('/api/v2/desktop/stock/workspace?branch_id='.$location->branch_id.'&stock_location_id='.(string) Str::ulid(), $freshHeaders)
            ->assertForbidden();
        $returnSourcesPath = '/api/v2/desktop/purchases/return/sources?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&invoice_id='.$source['invoice'];
        $this->getJson($returnSourcesPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.sources.0.receipt_line_id', $source['receipt_line'])
            ->assertJsonPath('data.sources.0.batch_id', $source['batch'])
            ->assertJsonCount(1, 'data.sources');
        $this->getJson($returnSourcesPath, $scoped)->assertStatus(409);
        $previewInput = [
            'branch_id' => $location->branch_id, 'location_id' => $location->id,
            'order_id' => $source['order'], 'invoice_id' => $source['invoice'], 'supplier_id' => $source['supplier'],
            'receipt_line_id' => $source['receipt_line'], 'batch_id' => $source['batch'],
            'quantity' => '2', 'landed_cost_treatment' => 'non_refundable',
        ];
        $this->postJson('/api/v2/desktop/purchases/return/preview', $previewInput, $freshHeaders)->assertOk()
            ->assertJsonPath('data.preview.expected_credit', '10.0000')
            ->assertJsonPath('data.preview.revised_due', '40.0000');
        $tenant->run(fn () => self::assertSame('10.0000', ProductBatch::query()->findOrFail($source['batch'])->available_quantity));
        $returnKey = (string) Str::uuid();
        $returnEvent = ['event_type' => 'purchase.return.v1', 'idempotency_key' => $returnKey, 'payload' => [
            'idempotency_key' => $returnKey, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
            'order_id' => $source['order'], 'invoice_id' => $source['invoice'], 'supplier_id' => $source['supplier'],
            'receipt_line_id' => $source['receipt_line'], 'batch_id' => $source['batch'], 'location_id' => $location->id,
            'business_date' => $source['day'], 'quantity' => '2', 'expected_quantity' => '10',
            'expected_total' => '50', 'expected_paid' => '0', 'expected_due' => '50', 'expected_credit' => '10',
            'expected_inventory_value' => '10', 'confirmed_refund' => '0', 'landed_cost_treatment' => 'non_refundable',
            'settlement_method' => 'credit', 'reason' => 'Fixture supplier return',
        ]];
        $staleReturn = $returnEvent;
        $staleReturn['payload']['expected_due'] = '49';
        $postSale($staleReturn)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $tenant->run(fn () => self::assertSame('10.0000', ProductBatch::query()->findOrFail($source['batch'])->available_quantity));
        $returnId = $postSale($returnEvent)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($returnEvent)->assertOk()->assertJsonPath('data.results.0.server_id', $returnId);
        $changedReturn = $returnEvent;
        $changedReturn['payload']['reason'] = 'Changed return';
        $postSale($changedReturn)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $tenant->run(function () use ($source, $returnKey): void {
            self::assertSame('8.0000', ProductBatch::query()->findOrFail($source['batch'])->available_quantity);
            self::assertSame('40.0000', PurchaseInvoice::query()->findOrFail($source['invoice'])->balance_due);
            self::assertSame(1, StockMovement::query()->where('idempotency_key', 'supplier-return:'.$returnKey)->count());
        });
        // A different, fully untouched unpaid purchase is eligible for full reversal.
        $correctionSource = $createPurchaseSource('CORRECTION');
        config(['pharmacy.native_purchase_correction_v1' => true]);
        $correctionPath = '/api/v2/desktop/purchases/corrections?branch_id='.$location->branch_id.'&stock_location_id='.$location->id;
        $this->getJson($correctionPath.'&invoice_id='.$correctionSource['invoice'], $freshHeaders)->assertOk()
            ->assertJsonPath('data.original.order_id', $correctionSource['order'])
            ->assertJsonPath('data.original.receipt_ids.0', $correctionSource['receipt'])
            ->assertJsonPath('data.original.total', '50.0000');
        $this->getJson($correctionPath.'&invoice_id='.$correctionSource['invoice'], $scoped)->assertStatus(409);
        $correctionKey = (string) Str::uuid();
        $correctionEvent = ['event_type' => 'purchase.correction.v1', 'idempotency_key' => $correctionKey, 'payload' => [
            'idempotency_key' => $correctionKey, 'actor_id' => (string) $owner->id,
            'scope_revision' => $freshScope['revision'], 'order_id' => $correctionSource['order'],
            'invoice_id' => $correctionSource['invoice'], 'supplier_id' => $correctionSource['supplier'],
            'location_id' => $location->id, 'business_date' => $correctionSource['day'],
            'expected_total' => '50', 'expected_receipt_ids' => [$correctionSource['receipt']],
            'reason' => 'Fixture correction',
        ]];
        $staleCorrection = $correctionEvent;
        $staleCorrection['payload']['expected_total'] = '49';
        $postSale($staleCorrection)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $replacementId = $postSale($correctionEvent)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($correctionEvent)->assertOk()->assertJsonPath('data.results.0.server_id', $replacementId);
        $changedCorrection = $correctionEvent;
        $changedCorrection['payload']['reason'] = 'Changed correction';
        $postSale($changedCorrection)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $expectedLine = $tenant->run(function () use ($correctionSource, $replacementId): array {
            self::assertSame('0.0000', ProductBatch::query()->findOrFail($correctionSource['batch'])->available_quantity);
            self::assertSame('cancelled', PurchaseOrder::query()->findOrFail($correctionSource['order'])->status);
            self::assertSame('cancelled', PurchaseInvoice::query()->findOrFail($correctionSource['invoice'])->status);
            self::assertSame('0.0000', PurchaseInvoice::query()->findOrFail($correctionSource['invoice'])->balance_due);
            $replacement = PurchaseOrder::query()->findOrFail($replacementId);
            self::assertSame('draft', $replacement->status);

            return $replacement->lines()->sole()->only(['id', 'medicine_id', 'ordered_quantity', 'unit_cost', 'discount_amount', 'landed_cost_allocated']);
        });
        $this->getJson($correctionPath, $freshHeaders)->assertOk()->assertJsonPath('data.drafts.0.id', $replacementId);
        $this->getJson($correctionPath.'&draft_id='.$replacementId, $freshHeaders)->assertOk()
            ->assertJsonPath('data.draft.id', $replacementId)
            ->assertJsonPath('data.draft.lines.0.id', $expectedLine['id']);
        $replacementMedicine = $tenant->run(function (): string {
            Medicine::query()->create(['medicine_code' => 'WINDOWS-EDIT-INACTIVE', 'brand_name' => 'Inactive replacement', 'is_active' => false]);

            return Medicine::query()->create(['medicine_code' => 'WINDOWS-EDIT-ACTIVE', 'brand_name' => 'Active replacement'])->id;
        });
        $medicinePath = '/api/v2/desktop/purchases/corrections/medicines?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&draft_id='.$replacementId.'&q=WINDOWS-EDIT';
        $this->getJson($medicinePath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.draft_id', $replacementId)
            ->assertJsonPath('data.medicines.0.id', $replacementMedicine)
            ->assertJsonCount(1, 'data.medicines');
        $this->getJson($medicinePath, $scoped)->assertStatus(409);
        $completeKey = (string) Str::uuid();
        $completion = ['event_type' => 'purchase.correction.complete.v1', 'idempotency_key' => $completeKey, 'payload' => [
            'idempotency_key' => $completeKey, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
            'purchase_order_id' => $replacementId, 'stock_location_id' => $location->id,
            'business_date' => $correctionSource['day'], 'expected_total' => '50',
            'expected_lines' => [$expectedLine],
            'lines' => [[
                'medicine_id' => $expectedLine['medicine_id'], 'ordered_quantity' => '6', 'unit_cost' => '5',
                'discount_amount' => '0', 'landed_cost_allocated' => '0',
                'batch_number' => 'WINDOWS-CORRECTED-LOT', 'expires_at' => today()->addYear()->toDateString(),
            ]],
            'due_date' => $correctionSource['day'],
        ]];
        $staleCompletion = $completion;
        $staleCompletion['payload']['expected_total'] = '49';
        $postSale($staleCompletion)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $completedInvoice = $postSale($completion)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($completion)->assertOk()->assertJsonPath('data.results.0.server_id', $completedInvoice);
        $tenant->run(function () use ($replacementId, $completedInvoice): void {
            $replacement = PurchaseOrder::query()->findOrFail($replacementId);
            self::assertSame('received', $replacement->status);
            self::assertSame(1, $replacement->receipts()->count());
            self::assertSame(1, $replacement->invoices()->count());
            self::assertSame('30.0000', PurchaseInvoice::query()->findOrFail($completedInvoice)->balance_due);
            self::assertSame('6.0000', ProductBatch::query()->where('batch_number', 'WINDOWS-CORRECTED-LOT')->sole()->available_quantity);
        });
        $creditCustomer = $tenant->run(fn () => Customer::query()->create([
            'name' => 'Windows credit fixture', 'credit_limit' => '30', 'is_active' => true,
        ])->id);
        $customersPath = '/api/v2/desktop/pos/customers?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&q=Windows%20credit';
        $this->getJson($customersPath, $freshHeaders)->assertOk()->assertJsonPath('data.customers.0.id', $creditCustomer);
        $this->getJson($customersPath, $scoped)->assertStatus(409);
        $creditSale = $saleEvent;
        $creditSale['idempotency_key'] = 'windows:fixture:credit';
        $creditSale['payload'] = array_replace($creditSale['payload'], [
            'idempotency_key' => $creditSale['idempotency_key'], 'local_id' => $creditSale['idempotency_key'],
            'checkout_protocol' => 'connected_checkout_v1', 'customer_id' => $creditCustomer,
            'expected_checkout_total' => '20', 'payments' => [['method' => 'cash', 'amount' => '5'], ['method' => 'credit', 'amount' => '15']],
        ]);
        $short = $creditSale;
        $short['payload']['payments'][1]['amount'] = '14';
        $postSale($short)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $creditId = $postSale($creditSale)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($creditSale)->assertOk()->assertJsonPath('data.results.0.server_id', $creditId);
        $receiptPath = '/api/v2/desktop/pos/receipt?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&sale_id='.$creditId;
        $this->getJson($receiptPath.'&idempotency_key='.urlencode($creditSale['idempotency_key']), $freshHeaders)->assertOk()
            ->assertJsonPath('data.sale_id', $creditId)->assertJsonPath('data.total', '20.0000')
            ->assertJsonPath('data.paid', '5.0000')->assertJsonPath('data.due', '15.0000')
            ->assertJsonMissingPath('data.lines.0.cost_total');
        $this->getJson($receiptPath.'&idempotency_key=wrong', $freshHeaders)->assertNotFound();
        $this->getJson($receiptPath.'&idempotency_key='.urlencode($creditSale['idempotency_key']), $scoped)->assertStatus(409);
        $tenant->run(function () use ($creditId, $batchId): void {
            self::assertSame('15.0000', Sale::query()->findOrFail($creditId)->due_total);
            self::assertSame('4.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity);
        });
        config(['license_standalone_activation.connected_windows_purchase_write_enabled' => false,
            'license_standalone_activation.connected_windows_adjustment_write_enabled' => false]);

        // The long integration scenario has exhausted its per-token request budget.
        // Reset only this fixture's desktop API counter; production throttling
        // and all device proof/session/branch middleware remain unchanged.
        $desktopIdentity = hash('sha256', substr($freshHeaders['Authorization'], 7));
        RateLimiter::clear(md5('desktop-api'.'desktop-api|'.$desktopIdentity));
        RateLimiter::clear(md5('license-activation'.'license-activation|'.request()->ip().'|'));
        config(['license_standalone_activation.connected_windows_receive_purchase_enabled' => true]);
        $newPurchaseKey = (string) Str::uuid();
        $day = $correctionSource['day'];
        $newPurchase = ['event_type' => 'connected.purchase.receive.v1', 'idempotency_key' => $newPurchaseKey, 'payload' => [
            'idempotency_key' => $newPurchaseKey, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
            'stock_location_id' => $location->id, 'supplier_id' => $correctionSource['supplier'],
            'business_date' => $day, 'due_date' => $day, 'expected_total' => '12',
            'lines' => [['medicine_id' => $medicineId, 'ordered_quantity' => '3', 'unit_cost' => '4',
                'batch_number' => 'WINDOWS-NEW-RECEIPT', 'expires_at' => today()->addYear()->toDateString(), 'sale_price' => '10']],
        ]];
        $stalePurchase = $newPurchase;
        $stalePurchase['payload']['expected_total'] = '11';
        $postSale($stalePurchase)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $newInvoice = $postSale($newPurchase)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($newPurchase)->assertOk()->assertJsonPath('data.results.0.server_id', $newInvoice);
        $tenant->run(function () use ($newInvoice): void {
            self::assertSame('12.0000', PurchaseInvoice::query()->findOrFail($newInvoice)->balance_due);
            self::assertSame('3.0000', ProductBatch::query()->where('batch_number', 'WINDOWS-NEW-RECEIPT')->sole()->available_quantity);
        });
        config(['license_standalone_activation.connected_windows_receive_purchase_enabled' => false]);
        $paymentKey = (string) Str::uuid();
        $payment = ['event_type' => 'mobile.customer.payment', 'idempotency_key' => $paymentKey, 'payload' => [
            'idempotency_key' => $paymentKey, 'actor_id' => (string) $owner->id,
            'scope_revision' => $freshScope['revision'], 'stock_location_id' => $location->id,
            'invoice_id' => $creditId, 'party_id' => $creditCustomer, 'amount' => '5',
            'expected_balance' => '15', 'currency' => 'AFN', 'method' => 'cash', 'business_date' => $day,
        ]];
        $postSale($payment)->assertOk()->assertJsonPath('data.results.0.code', 'windows_settlement_disabled');
        config(['license_standalone_activation.connected_windows_settlement_enabled' => true]);
        $settlementPath = '/api/v2/desktop/settlements/choices?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&kind=customer&q=Windows%20credit';
        $this->getJson($settlementPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.items.0.id', $creditId)->assertJsonPath('data.items.0.due', '15.0000');
        $this->getJson($settlementPath, $scoped)->assertStatus(409);
        $wrongBalance = $payment;
        $wrongBalance['payload']['expected_balance'] = '14';
        $postSale($wrongBalance)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $paymentId = $postSale($payment)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($payment)->assertOk()->assertJsonPath('data.results.0.server_id', $paymentId);
        $tenant->run(fn () => self::assertSame('10.0000', Sale::query()->findOrFail($creditId)->due_total));
        $supplierPaymentKey = (string) Str::uuid();
        $supplierPayment = ['event_type' => 'mobile.supplier.payment', 'idempotency_key' => $supplierPaymentKey, 'payload' => [
            'idempotency_key' => $supplierPaymentKey, 'actor_id' => (string) $owner->id,
            'scope_revision' => $freshScope['revision'], 'stock_location_id' => $location->id,
            'invoice_id' => $newInvoice, 'party_id' => $correctionSource['supplier'], 'amount' => '5',
            'expected_balance' => '12', 'currency' => 'AFN', 'method' => 'cash', 'business_date' => $day,
        ]];
        $supplierChoicesPath = '/api/v2/desktop/settlements/choices?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&kind=supplier&q=Fixture%20supplier';
        $this->getJson($supplierChoicesPath, $scoped)->assertStatus(409);
        $supplierChoices = $this->getJson($supplierChoicesPath, $freshHeaders)->assertOk()->json('data.items');
        $invoiceChoice = collect($supplierChoices)->firstWhere('id', $newInvoice);
        self::assertNotNull($invoiceChoice);
        self::assertSame('12.0000', $invoiceChoice['due']);
        $staleSupplierPayment = $supplierPayment;
        $staleSupplierPayment['payload']['expected_balance'] = '11';
        $postSale($staleSupplierPayment)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $tenant->run(fn () => self::assertSame('12.0000', PurchaseInvoice::query()->findOrFail($newInvoice)->balance_due));
        $supplierPaymentId = $postSale($supplierPayment)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($supplierPayment)->assertOk()->assertJsonPath('data.results.0.server_id', $supplierPaymentId);
        $tenant->run(fn () => self::assertSame('7.0000', PurchaseInvoice::query()->findOrFail($newInvoice)->balance_due));
        config(['license_standalone_activation.connected_windows_settlement_enabled' => false]);
        $postSale($supplierPayment)->assertOk()->assertJsonPath('data.results.0.code', 'windows_settlement_disabled');

        // Replenish only the disposable fixture's request budget for this scenario.
        RateLimiter::clear(md5('desktop-api'.'desktop-api|'.$desktopIdentity));
        RateLimiter::clear(md5('license-activation'.'license-activation|'.request()->ip().'|'));
        $expiredBatch = $tenant->run(function () use ($medicineId, $location, $owner) {
            $batch = ProductBatch::query()->create([
                'medicine_id' => $medicineId, 'branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
                'batch_number' => 'WINDOWS-EXPIRED-FIXTURE', 'batch_key' => 'WINDOWS-EXPIRED-FIXTURE',
                'expires_at' => today()->subDay(), 'status' => 'active', 'received_quantity' => 3,
                'available_quantity' => 0, 'purchase_cost' => 4, 'sale_price' => 10,
            ]);
            app(StockMovementService::class)->record($batch, '3', 'receipt', 'test', 'windows-expired-seed', 'windows:expired:seed', $owner->id);

            return $batch->id;
        });
        $writeOffKey = (string) Str::uuid();
        $writeOff = ['event_type' => 'mobile.inventory.write_off', 'idempotency_key' => $writeOffKey, 'payload' => [
            'idempotency_key' => $writeOffKey, 'actor_id' => (string) $owner->id,
            'scope_revision' => $freshScope['revision'], 'stock_location_id' => $location->id,
            'batch_id' => $expiredBatch, 'quantity' => '3', 'reason' => 'Expired fixture stock',
        ]];
        $expiredPath = $stockPath.'&q=WINDOWS-EXPIRED-FIXTURE';
        $this->getJson($expiredPath, $freshHeaders)->assertOk()->assertJsonPath('data.write_off_enabled', false);
        $postSale($writeOff)->assertOk()->assertJsonPath('data.results.0.code', 'windows_write_off_disabled');
        config(['license_standalone_activation.connected_windows_write_off_enabled' => true]);
        $unsigned($writeOff)->assertUnauthorized();
        $this->getJson($expiredPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.write_off_enabled', true)
            ->assertJsonPath('data.batches.0.id', $expiredBatch)
            ->assertJsonPath('data.batches.0.available', '3.0000');
        $wrongWriteOff = $writeOff;
        $wrongWriteOff['payload']['quantity'] = '2';
        $postSale($wrongWriteOff)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $wrongWriteOff['payload']['batch_id'] = (string) Str::ulid();
        $postSale($wrongWriteOff)->assertOk()->assertJsonPath('data.results.0.code', 'branch_reference_denied');
        $wrongWriteOff['payload']['batch_id'] = $batchId;
        $postSale($wrongWriteOff)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $tenant->run(fn () => self::assertSame('3.0000', ProductBatch::query()->findOrFail($expiredBatch)->available_quantity));
        $writeOffId = $postSale($writeOff)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($writeOff)->assertOk()->assertJsonPath('data.results.0.server_id', $writeOffId);
        $changedWriteOff = $writeOff;
        $changedWriteOff['payload']['reason'] = 'Changed write-off reason';
        $postSale($changedWriteOff)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $tenant->run(function () use ($expiredBatch, $writeOffKey, $writeOffId): void {
            self::assertSame('0.0000', ProductBatch::query()->findOrFail($expiredBatch)->available_quantity);
            $movement = StockMovement::query()->where('idempotency_key', $writeOffKey)->sole();
            self::assertSame('-3.0000', $movement->quantity_delta);
            self::assertSame($writeOffId, (string) $movement->source_id);
            self::assertSame('expired_write_off', $movement->metadata['reason_code']);
        });
        config(['license_standalone_activation.connected_windows_write_off_enabled' => false]);

        RateLimiter::clear(md5('desktop-api'.'desktop-api|'.$desktopIdentity));
        RateLimiter::clear(md5('license-activation'.'license-activation|'.request()->ip().'|'));
        $originalSaleLine = $tenant->run(fn () => Sale::query()->findOrFail($saleId)->lines()->sole()->id);
        $returnSaleKey = (string) Str::uuid();
        $saleReturn = ['event_type' => 'mobile.branch.sale.return', 'idempotency_key' => $returnSaleKey, 'payload' => [
            'idempotency_key' => $returnSaleKey, 'actor_id' => (string) $owner->id,
            'scope_revision' => $freshScope['revision'], 'stock_location_id' => $location->id,
            'sale_id' => $saleId, 'business_date' => $day, 'reason' => 'Fixture customer return',
            'expected_due' => '0', 'expected_return_total' => '10',
            'lines' => [['sale_line_id' => $originalSaleLine, 'quantity' => '1']],
            'refunds' => [['method' => 'cash', 'amount' => '10']],
        ]];
        $postSale($saleReturn)->assertOk()->assertJsonPath('data.results.0.code', 'windows_sale_return_disabled');
        config(['license_standalone_activation.connected_windows_sale_return_enabled' => true]);
        $unsigned($saleReturn)->assertUnauthorized();
        $originalSaleNumber = $tenant->run(fn () => Sale::query()->findOrFail($saleId)->sale_number);
        $returnSourcesPath = '/api/v2/desktop/sales/returns/sources?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&sale_number='.urlencode($originalSaleNumber);
        $this->getJson($returnSourcesPath, $scoped)->assertStatus(409);
        $this->getJson($returnSourcesPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.sale_id', $saleId)->assertJsonPath('data.lines.0.id', $originalSaleLine);
        $returnQuote = ['branch_id' => $location->branch_id, 'stock_location_id' => $location->id,
            'sale_id' => $saleId, 'lines' => [['sale_line_id' => $originalSaleLine, 'quantity' => '1']]];
        $this->postJson('/api/v2/desktop/sales/returns/quote', $returnQuote, $freshHeaders)->assertOk()
            ->assertJsonPath('data.total', '10.0000')->assertJsonPath('data.refunds.0.method', 'cash')
            ->assertJsonPath('data.refunds.0.amount', '10.0000');
        $tooMuch = $returnQuote;
        $tooMuch['lines'][0]['quantity'] = '100';
        $this->postJson('/api/v2/desktop/sales/returns/quote', $tooMuch, $freshHeaders)->assertUnprocessable();
        $staleSaleReturn = $saleReturn;
        $staleSaleReturn['payload']['expected_return_total'] = '9';
        $postSale($staleSaleReturn)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $staleSaleReturn = $saleReturn;
        $staleSaleReturn['payload']['refunds'][0]['method'] = 'bank';
        $postSale($staleSaleReturn)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $tenant->run(fn () => self::assertSame('4.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity));
        $saleReturnId = $postSale($saleReturn)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($saleReturn)->assertOk()->assertJsonPath('data.results.0.server_id', $saleReturnId);
        $changedSaleReturn = $saleReturn;
        $changedSaleReturn['payload']['reason'] = 'Changed original return';
        $postSale($changedSaleReturn)->assertOk()->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict');
        $tenant->run(function () use ($saleReturnId, $returnSaleKey, $batchId): void {
            $return = SaleReturn::query()->where('idempotency_key', $returnSaleKey)->sole();
            self::assertSame($saleReturnId, $return->id);
            self::assertSame('10.0000', $return->refund_total);
            self::assertSame('cash', $return->refunds()->sole()->method);
            self::assertSame('5.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity);
        });
        config(['license_standalone_activation.connected_windows_sale_return_enabled' => false]);

        $transferKey = (string) Str::uuid();
        $transferRequest = ['event_type' => 'connected.branch.transfer.request.v1', 'idempotency_key' => $transferKey, 'payload' => [
            'idempotency_key' => $transferKey, 'actor_id' => (string) $owner->id,
            'scope_revision' => $freshScope['revision'], 'stock_location_id' => $location->id,
            'destination_location_id' => (string) Str::ulid(),
            'lines' => [['source_batch_id' => $batchId, 'quantity' => '1']],
        ]];
        $postSale($transferRequest)->assertOk()->assertJsonPath('data.results.0.code', 'windows_transfer_request_disabled');
        config(['license_standalone_activation.connected_windows_transfer_request_enabled' => true]);
        $unsigned($transferRequest)->assertUnauthorized();
        $postSale($transferRequest)->assertOk()->assertJsonPath('data.results.0.code', 'branch_operation_denied');
        $tenant->run(fn () => self::assertSame('5.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity));
        config(['license_standalone_activation.connected_windows_transfer_request_enabled' => false]);

        RateLimiter::clear(md5('desktop-api'.'desktop-api|'.$desktopIdentity));
        RateLimiter::clear(md5('license-activation'.'license-activation|'.request()->ip().'|'));
        $destination = $tenant->run(function () {
            $branch = Branch::query()->create(['code' => 'WINDOWS-BRANCH-2', 'name' => 'Transfer destination', 'is_active' => true, 'is_default' => false]);

            return StockLocation::query()->create([
                'branch_id' => $branch->id, 'code' => 'WINDOWS-LOC-2', 'name' => 'Transfer destination',
                'kind' => 'store', 'is_default' => false, 'is_active' => true,
            ]);
        });
        $transferScope = $this->getJson($scopePath, $headers)->assertOk()->json('data');
        self::assertContains($destination->id, $transferScope['location_ids']);
        $transferHeaders = [...$headers, 'X-Darmaltoon-Branch-Scope' => $transferScope['revision']];
        $postTransfer = function (array $event) use ($transferHeaders, $device) {
            $body = json_encode(['events' => [$event]], JSON_THROW_ON_ERROR);
            $challenge = $this->postJson('/api/v2/desktop/sync/push/challenge', [
                'body_sha256' => hash('sha256', $body),
            ], $transferHeaders)->assertOk()->json('data');

            return $this->postJson('/api/v2/desktop/sync/push', ['events' => [$event]], [
                ...$transferHeaders, 'X-Darmaltoon-Operation-Challenge' => $challenge['challenge_token'],
                'X-Darmaltoon-Operation-Signature' => base64_encode(sodium_crypto_sign_detached($challenge['signing_payload'], sodium_crypto_sign_secretkey($device))),
            ]);
        };
        config(['license_standalone_activation.connected_windows_transfer_request_enabled' => true]);
        $transferRequest['payload']['destination_location_id'] = $destination->id;
        $transferRequest['payload']['scope_revision'] = $transferScope['revision'];
        $transferId = $postTransfer($transferRequest)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postTransfer($transferRequest)->assertOk()->assertJsonPath('data.results.0.server_id', $transferId);
        $transferLine = $tenant->run(fn () => BranchStockTransfer::query()->findOrFail($transferId)->lines()->sole()->id);
        $transferWorkspacePath = '/api/v2/desktop/transfers/workspace?branch_id='.$location->branch_id.'&stock_location_id='.$location->id;
        $this->getJson($transferWorkspacePath, $freshHeaders)->assertStatus(409);
        $this->getJson($transferWorkspacePath, $transferHeaders)->assertOk()
            ->assertJsonPath('data.can_request', true)->assertJsonPath('data.items.0.id', $transferId)
            ->assertJsonPath('data.items.0.lines.0.id', $transferLine)
            ->assertJsonPath('data.items.0.actions', []);
        $transition = function (string $operation, string $endpoint, array $lines = []) use ($transferId, $transferScope, $owner): array {
            $key = (string) Str::uuid();

            return ['event_type' => 'connected.branch.transfer.transition.v1', 'idempotency_key' => $key, 'payload' => [
                'idempotency_key' => $key, 'actor_id' => (string) $owner->id, 'scope_revision' => $transferScope['revision'],
                'stock_location_id' => $endpoint, 'transfer_id' => $transferId, 'operation' => $operation, 'lines' => $lines,
            ]];
        };
        $approve = $transition('approve', $location->id);
        $postTransfer($approve)->assertOk()->assertJsonPath('data.results.0.code', 'windows_transfer_transition_disabled');
        config(['license_standalone_activation.connected_windows_transfer_transition_enabled' => true]);
        $this->postJson('/api/v2/desktop/sync/push', ['events' => [$approve]], $transferHeaders)->assertUnauthorized();
        $dispatch = $transition('dispatch', $location->id);
        $postTransfer($dispatch)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $postTransfer($transition('approve', $destination->id))->assertOk()->assertJsonPath('data.results.0.code', 'branch_operation_denied');
        $postTransfer($approve)->assertOk()->assertJsonPath('data.results.0.server_id', $transferId);
        $tenant->run(fn () => self::assertSame('5.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity));
        $postTransfer($dispatch)->assertOk()->assertJsonPath('data.results.0.server_id', $transferId);
        $postTransfer($dispatch)->assertOk()->assertJsonPath('data.results.0.server_id', $transferId);
        $tenant->run(fn () => self::assertSame('4.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity));
        $postTransfer($transition('receive', $location->id, [['line_id' => $transferLine, 'quantity' => '1']]))
            ->assertOk()->assertJsonPath('data.results.0.code', 'branch_operation_denied');
        $postTransfer($transition('receive', $destination->id, [['line_id' => $transferLine, 'quantity' => '2']]))
            ->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $receive = $transition('receive', $destination->id, [['line_id' => $transferLine, 'quantity' => '1']]);
        $postTransfer($receive)->assertOk()->assertJsonPath('data.results.0.server_id', $transferId);
        $postTransfer($receive)->assertOk()->assertJsonPath('data.results.0.server_id', $transferId);
        $tenant->run(function () use ($transferId, $destination, $batchId): void {
            $transfer = BranchStockTransfer::query()->findOrFail($transferId);
            self::assertSame('received', $transfer->status);
            self::assertSame(4, $transfer->events()->count());
            $target = ProductBatch::query()->findOrFail($transfer->lines()->sole()->destination_batch_id);
            self::assertSame($destination->id, $target->stock_location_id);
            self::assertSame('1.0000', $target->available_quantity);
            self::assertSame('4.0000', ProductBatch::query()->findOrFail($batchId)->available_quantity);
        });
        config(['license_standalone_activation.connected_windows_transfer_request_enabled' => false,
            'license_standalone_activation.connected_windows_transfer_transition_enabled' => false]);
        $tenant->run(fn () => Branch::query()->findOrFail($destination->branch_id)->update(['is_active' => false]));
        $this->getJson($scopePath, $headers)->assertOk()->assertJsonPath('data.revision', $freshScope['revision']);

        RateLimiter::clear(md5('desktop-api'.'desktop-api|'.$desktopIdentity));
        RateLimiter::clear(md5('license-activation'.'license-activation|'.request()->ip().'|'));
        $expenseAccounts = $tenant->run(fn () => [
            app(AccountingProvisioner::class)->account('operating_expense')->id,
            app(AccountingProvisioner::class)->account('cash_on_hand')->id,
        ]);
        $cashBeforeExpense = $tenant->run(fn () => app(DailyClosingService::class)->snapshot($location)['expected_cash']);
        $expenseKey = (string) Str::uuid();
        $expenseEvent = ['event_type' => 'connected.expense.post.v1', 'idempotency_key' => $expenseKey, 'payload' => [
            'idempotency_key' => $expenseKey, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
            'stock_location_id' => $location->id, 'business_date' => $day, 'currency' => 'AFN',
            'expense_account_id' => $expenseAccounts[0], 'payment_account_id' => $expenseAccounts[1],
            'amount' => '2', 'payee' => 'Fixture expense',
        ]];
        $postSale($expenseEvent)->assertOk()->assertJsonPath('data.results.0.code', 'windows_expense_disabled');
        config(['license_standalone_activation.connected_windows_expense_enabled' => true]);
        $unsigned($expenseEvent)->assertUnauthorized();
        $invalidExpense = $expenseEvent;
        $invalidExpense['payload']['amount'] = '0';
        $postSale($invalidExpense)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $expenseId = $postSale($expenseEvent)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($expenseEvent)->assertOk()->assertJsonPath('data.results.0.server_id', $expenseId);
        $changedExpense = $expenseEvent;
        $changedExpense['payload']['amount'] = '3';
        $postSale($changedExpense)->assertOk()->assertJsonPath('data.results.0.code', 'branch_idempotency_conflict');
        $tenant->run(function () use ($expenseId, $location, $cashBeforeExpense): void {
            $expense = Expense::query()->findOrFail($expenseId);
            self::assertSame($location->id, $expense->stock_location_id);
            self::assertSame('2.0000', $expense->amount);
            self::assertSame((string) BigDecimal::of($cashBeforeExpense)->minus('2')->toScale(4),
                app(DailyClosingService::class)->snapshot($location)['expected_cash']);
        });
        config(['license_standalone_activation.connected_windows_expense_enabled' => false]);

        $financePath = '/api/v2/desktop/finance/workspace?branch_id='.$location->branch_id.'&stock_location_id='.$location->id;

        $historyPath = '/api/v2/desktop/finance/history?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&from='.$day.'&to='.$day;

        $administrationPath = '/api/v2/desktop/administration/workspace?branch_id='.$location->branch_id.'&stock_location_id='.$location->id;
        $this->getJson($administrationPath, $scoped)->assertStatus(409);
        $this->getJson($administrationPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.management_channel', 'web')
            ->assertJsonPath('data.can_review_users', true)->assertJsonPath('data.can_review_roles', true)
            ->assertJsonPath('data.can_review_settings', true)
            ->assertJsonMissingPath('data.users.0.password')->assertJsonMissingPath('data.users.0.remember_token')
            ->assertJsonStructure(['data' => ['users', 'roles', 'settings']]);

        $detailsPath = '/api/v2/desktop/reports/details?branch_id='.$location->branch_id.'&stock_location_id='.$location->id.'&from='.$day.'&to='.$day;
        $this->getJson($detailsPath.'&kind=sales', $scoped)->assertStatus(409);
        foreach (['sales', 'returns', 'purchases', 'movements'] as $kind) {
            $this->getJson($detailsPath.'&kind='.$kind, $freshHeaders)->assertOk()
                ->assertJsonPath('data.kind', $kind)->assertJsonPath('data.from', $day)
                ->assertJsonPath('data.stock_location_id', $location->id)
                ->assertJsonStructure(['data' => ['columns', 'rows', 'next_cursor']]);
        }
        $this->getJson($detailsPath.'&kind=invalid', $freshHeaders)->assertUnprocessable();

        $this->getJson($historyPath, $scoped)->assertStatus(409);
        $this->getJson($historyPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.from', $day)->assertJsonPath('data.to', $day)
            ->assertJsonPath('data.currency', 'AFN')
            ->assertJsonPath('data.stock_and_receivables_basis', 'current_snapshot')
            ->assertJsonPath('data.cash_balance_basis', 'through_period_end')
            ->assertJsonStructure(['data' => ['metrics' => ['revenue', 'cogs', 'gross_profit', 'expenses', 'net_income', 'cash_balance']]]);
        $this->getJson(str_replace('from='.$day, 'from=2000-01-01', $historyPath), $freshHeaders)->assertUnprocessable();

        $this->getJson($financePath, $scoped)->assertStatus(409);
        $this->getJson($financePath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.expenses.0.id', $expenseId)->assertJsonPath('data.can_reverse_expense', false);
        $reverseExpenseKey = (string) Str::uuid();
        $reverseExpense = ['event_type' => 'connected.expense.reverse.v1', 'idempotency_key' => $reverseExpenseKey, 'payload' => [
            'idempotency_key' => $reverseExpenseKey, 'actor_id' => (string) $owner->id,
            'scope_revision' => $freshScope['revision'], 'stock_location_id' => $location->id,
            'business_date' => $day, 'expense_id' => $expenseId, 'expected_amount' => '2', 'reason' => 'Fixture reversal',
        ]];
        $postSale($reverseExpense)->assertOk()->assertJsonPath('data.results.0.code', 'windows_expense_reversal_disabled');
        config(['license_standalone_activation.connected_windows_expense_reversal_enabled' => true]);
        $unsigned($reverseExpense)->assertUnauthorized();
        $staleExpense = $reverseExpense;
        $staleExpense['payload']['expected_amount'] = '3';
        $postSale($staleExpense)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $postSale($reverseExpense)->assertOk()->assertJsonPath('data.results.0.server_id', $expenseId);
        $postSale($reverseExpense)->assertOk()->assertJsonPath('data.results.0.server_id', $expenseId);
        $tenant->run(function () use ($expenseId, $location, $cashBeforeExpense): void {
            self::assertSame('reversed', Expense::query()->findOrFail($expenseId)->status);
            self::assertSame($cashBeforeExpense, app(DailyClosingService::class)->snapshot($location)['expected_cash']);
        });
        config(['license_standalone_activation.connected_windows_expense_reversal_enabled' => false]);

        RateLimiter::clear(md5('desktop-api'.'desktop-api|'.$desktopIdentity));
        RateLimiter::clear(md5('license-activation'.'license-activation|'.request()->ip().'|'));
        $shiftEvent = function (string $operation, ?string $shiftId, string $cash) use ($owner, $freshScope, $location, $day): array {
            $key = (string) Str::uuid();

            return ['event_type' => 'mobile.cashier.shift', 'idempotency_key' => $key, 'payload' => [
                'idempotency_key' => $key, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
                'stock_location_id' => $location->id, 'business_date' => $day,
                'operation' => $operation, 'shift_id' => $shiftId, 'cash' => $cash, 'notes' => 'Fixture shift',
            ]];
        };
        $openShift = $shiftEvent('open', null, '10');
        $postSale($openShift)->assertOk()->assertJsonPath('data.results.0.code', 'windows_cashier_shift_disabled');
        config(['license_standalone_activation.connected_windows_cashier_shift_enabled' => true]);
        $unsigned($openShift)->assertUnauthorized();
        $shiftId = $postSale($openShift)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($openShift)->assertOk()->assertJsonPath('data.results.0.server_id', $shiftId);
        $this->getJson($financePath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.shift.id', $shiftId)->assertJsonPath('data.can_close_shift', true)
            ->assertJsonPath('data.can_finalize', false);
        $postSale($shiftEvent('finalize', null, '10'))->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $closeShift = $shiftEvent('close', $shiftId, '10');
        $postSale($closeShift)->assertOk()->assertJsonPath('data.results.0.server_id', $shiftId);
        $postSale($closeShift)->assertOk()->assertJsonPath('data.results.0.server_id', $shiftId);
        $expectedCash = $tenant->run(fn () => app(DailyClosingService::class)->snapshot($location)['expected_cash']);
        $finalizeShift = $shiftEvent('finalize', null, $expectedCash);
        $closingId = $postSale($finalizeShift)->assertOk()->assertJsonPath('data.results.0.status', 'accepted')->json('data.results.0.server_id');
        $postSale($finalizeShift)->assertOk()->assertJsonPath('data.results.0.server_id', $closingId);
        $this->getJson($financePath, $freshHeaders)->assertOk()->assertJsonPath('data.closing.status', 'finalized');
        $closingCommand = function (string $operation, string $status) use ($owner, $freshScope, $location, $day, $closingId): array {
            $key = (string) Str::uuid();

            return ['event_type' => 'mobile.branch.closing.transition', 'idempotency_key' => $key, 'payload' => [
                'idempotency_key' => $key, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
                'stock_location_id' => $location->id, 'business_date' => $day, 'closing_id' => $closingId,
                'operation' => $operation, 'expected_status' => $status, 'reason' => 'Fixture closing review',
            ]];
        };
        $approval = $closingCommand('approve', 'finalized');
        $postSale($approval)->assertOk()->assertJsonPath('data.results.0.code', 'windows_closing_transition_disabled');
        config(['license_standalone_activation.connected_windows_closing_transition_enabled' => true]);
        $unsigned($approval)->assertUnauthorized();
        $postSale($approval)->assertOk()->assertJsonPath('data.results.0.server_id', $closingId);
        $postSale($approval)->assertOk()->assertJsonPath('data.results.0.server_id', $closingId);
        $postSale($closingCommand('reopen', 'finalized'))->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $reopen = $closingCommand('reopen', 'approved');
        $postSale($reopen)->assertOk()->assertJsonPath('data.results.0.server_id', $closingId);
        $this->getJson($financePath, $freshHeaders)->assertOk()->assertJsonPath('data.closing.status', 'reopened');
        config(['license_standalone_activation.connected_windows_cashier_shift_enabled' => false,
            'license_standalone_activation.connected_windows_closing_transition_enabled' => false]);

        RateLimiter::clear(md5('desktop-api'.'desktop-api|'.$desktopIdentity));
        RateLimiter::clear(md5('license-activation'.'license-activation|'.request()->ip().'|'));
        $adminReview = $this->getJson($administrationPath, $freshHeaders)->assertOk()->assertJsonPath('data.can_edit_profile', false)->json('data.settings.profile');
        $expectedProfile = array_intersect_key($adminReview, array_flip(['name', 'phone', 'address', 'receipt_footer']));
        $profileKey = (string) Str::uuid();
        $profileEvent = ['event_type' => 'connected.settings.profile.v1', 'idempotency_key' => $profileKey, 'payload' => [
            'idempotency_key' => $profileKey, 'actor_id' => (string) $owner->id, 'scope_revision' => $freshScope['revision'],
            'stock_location_id' => $location->id, 'expected' => $expectedProfile,
            'profile' => array_replace($expectedProfile, ['receipt_footer' => 'Fixture desktop receipt']),
        ]];
        $postSale($profileEvent)->assertOk()->assertJsonPath('data.results.0.code', 'windows_profile_settings_disabled');
        config(['license_standalone_activation.connected_windows_profile_settings_enabled' => true]);
        $unsigned($profileEvent)->assertUnauthorized();
        $staleProfile = $profileEvent;
        $staleProfile['payload']['expected']['name'] = 'Incorrect original name';
        $postSale($staleProfile)->assertOk()->assertJsonPath('data.results.0.status', 'rejected');
        $postSale($profileEvent)->assertOk()->assertJsonPath('data.results.0.server_id', $profileKey);
        $postSale($profileEvent)->assertOk()->assertJsonPath('data.results.0.server_id', $profileKey);
        $this->getJson($administrationPath, $freshHeaders)->assertOk()
            ->assertJsonPath('data.settings.profile.receipt_footer', 'Fixture desktop receipt');
        config(['license_standalone_activation.connected_windows_profile_settings_enabled' => false]);

        $tenant->run(fn () => User::query()->findOrFail($owner->id)->roles()->detach());
        $postSale($saleEvent)->assertStatus(409)->assertJsonPath('code', 'branch_scope_changed');
        config(['license_standalone_activation.connected_windows_sale_write_enabled' => false]);

        $failedCredentials = $signForLogin($sessionChallenge());
        $this->postJson($sessionLoginPath, array_replace($failedCredentials, ['password' => 'wrong']))->assertUnauthorized();
        $this->postJson($sessionLoginPath, $failedCredentials)->assertUnauthorized();

        config(['license_standalone_activation.connected_windows_enabled' => false]);
        $this->postJson($refreshPath, $refreshInput)->assertUnauthorized();
        $this->postJson($sessionChallengePath, $sessionInput)->assertNotFound();

        // The separate sync gate must never outlive the connected edition gate.
        $this->getJson($scopePath, $headers)->assertUnauthorized();
        config(['license_standalone_activation.connected_windows_enabled' => true]);
        $this->getJson($scopePath, $headers)->assertOk();

        // Revocation must immediately deny a previously issued bearer session,
        // even when both operational gates are enabled.
        LicenseActivation::query()->whereKey($result['activation_id'])->update(['revoked_at' => now()]);
        $this->getJson($scopePath, $headers)->assertUnauthorized();
        $this->postJson($refreshPath, $refreshInput)->assertUnauthorized();
        config(['license_standalone_activation.connected_windows_enabled' => false]);

    }

    public function test_connected_windows_keys_are_individual_and_last_slot_is_rechecked_at_redemption(): void
    {
        self::assertTrue(app()->environment('testing'));
        config([
            'database.connections.central.driver' => 'sqlite',
            'database.connections.central.database' => ':memory:',
            'database.connections.central.url' => null,
        ]);
        DB::purge('central');
        self::assertSame(':memory:', DB::connection('central')->getDatabaseName());
        $this->artisan('migrate:fresh', ['--database' => 'central', '--force' => true])->assertExitCode(0);
        $signing = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($signing)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($signing)),
            'license_standalone_activation.enabled' => true,
            'license_standalone_activation.connected_windows_enabled' => true,
        ]);
        $tenant = $this->createTenant(['slug' => 'connected-windows-grant-fixture']);
        $plan = Plan::query()->create([
            'name' => 'Connected plan', 'code' => 'CONNECTED-GRANT-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 1, 'max_windows_devices' => 2, 'max_branches' => 1,
            'offline_grace_days' => 7, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $subscription = Subscription::query()->create([
            'business_id' => $tenant->business->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'auto_renew' => false,
        ]);
        $legacyKey = app(LicenseKeyService::class)->rotate($subscription);
        $this->release($tenant, $subscription, EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'all_in_one',
            'web' => true, 'desktop' => true, 'mobile' => true, 'desktop_cloud_sync' => true,
            'max_active_users' => 4, 'max_branches' => 1, 'max_windows_devices' => 2,
            'max_lan_terminals' => 0, 'max_android_devices' => 1, 'max_ios_devices' => 1,
            'offline_verification_seconds' => 3600, 'features' => [],
        ]));
        $admin = PlatformAdmin::query()->create([
            'name' => 'Fixture support', 'email' => 'fixture-grant-support@example.test',
            'password' => 'fixture-password', 'is_active' => true,
        ]);
        config(['entitlement_admin.enabled' => true, 'license_security.write_enabled' => true,
            'license_security.write_admin_ids' => [(string) $admin->id]]);

        $devices = array_map(fn () => [(string) Str::uuid(), sodium_crypto_sign_keypair()], range(1, 3));
        $issue = fn (array $device) => $tenant->run(fn () => app(HostedReleasedLicenseAuthority::class)->withCurrent(
            (string) $tenant->id, (string) $subscription->id, (string) $subscription->license->id, $subscription->license->version,
            fn ($active, $quota, $subject, $central) => app(ConnectedWindowsActivationGrant::class)->issue(
                $central, $active, $quota, $subject, $device[0], DevicePublicKey::ed25519(sodium_crypto_sign_publickey($device[1])), $admin,
            ),
        ));
        try {
            $issue($devices[0]);
            self::fail('Connected grants are default off.');
        } catch (AuthenticationException) {
            $this->assertDatabaseCount(ConnectedWindowsActivationGrant::TABLE, 0, 'central');
        }
        config(['license_standalone_activation.connected_windows_grants_enabled' => true]);
        $input = static fn (array $device, string $key): array => [
            'license_key' => $key, 'mode' => 'connected', 'device_id' => $device[0],
            'key_algorithm' => 'ed25519', 'public_key' => base64_encode(sodium_crypto_sign_publickey($device[1])),
        ];
        $challenge = '/api/v2/desktop/activation/challenge';
        $complete = '/api/v2/desktop/activation/complete';
        $proof = function (array $device, string $key) use ($input, $challenge): array {
            $request = $input($device, $key);
            $data = $this->postJson($challenge, $request)->assertOk()->json('data');

            return [...$request, 'challenge_token' => $data['challenge_token'],
                'signature' => base64_encode(sodium_crypto_sign_detached($data['signing_payload'], sodium_crypto_sign_secretkey($device[1])))];
        };

        $first = $issue($devices[0]);
        $stale = $proof($devices[0], $first['activation_key']);
        $replacement = $issue($devices[0]);
        $second = $issue($devices[1]);
        $third = $issue($devices[2]);
        $this->postJson($complete, $stale)->assertUnauthorized();
        $this->postJson($challenge, $input($devices[0], $legacyKey))->assertUnauthorized();
        $this->postJson($challenge, $input($devices[1], $replacement['activation_key']))->assertUnauthorized();
        $this->postJson($challenge, $input([$devices[0][0], $devices[1][1]], $replacement['activation_key']))->assertUnauthorized();

        // Challenges can coexist, but the third proof must not consume a key
        // or create an activation after the two available slots are occupied.
        $thirdProof = $proof($devices[2], $third['activation_key']);
        $firstProof = $proof($devices[0], $replacement['activation_key']);
        $firstResult = $this->postJson($complete, $firstProof)->assertOk()->assertJsonMissingPath('data.setup_grant')->json('data');
        $this->postJson($complete, $firstProof)->assertUnauthorized();
        $this->postJson($complete, $proof($devices[1], $second['activation_key']))->assertOk();
        $this->postJson($complete, $thirdProof)->assertUnauthorized();
        $this->postJson($complete, $proof($devices[0], $replacement['activation_key']))->assertOk()
            ->assertJsonPath('data.activation_id', $firstResult['activation_id']);
        $claims = app(SignedTokenVerifier::class)->verify($firstResult['entitlement_token'], 'license_entitlements');
        self::assertSame(2, $claims['policy']['max_windows_devices']);
        self::assertArrayNotHasKey('offline_allocation', $claims);
        $refreshInput = ['entitlement_token' => $firstResult['entitlement_token'], 'device_id' => $devices[0][0]];
        $refresh = $this->postJson('/api/v2/desktop/activation/refresh/challenge', $refreshInput)->assertOk()->json('data');
        $refreshProof = json_decode($refresh['signing_payload'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('refresh_connected_entitlement', $refreshProof['intent']);
        self::assertSame(hash('sha256', "darmaltoon.connected-refresh.v1\0".$firstResult['entitlement_token']), $refreshProof['request_digest']);
        $this->postJson('/api/v2/desktop/activation/refresh/complete', [
            ...$refreshInput, 'challenge_token' => $refresh['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($refresh['signing_payload'], sodium_crypto_sign_secretkey($devices[0][1]))),
        ])->assertOk()->assertJsonPath('data.activation_id', $firstResult['activation_id']);
        $this->assertDatabaseCount('license_activations', 2, 'central');
        $this->assertDatabaseHas('licenses', ['id' => $subscription->license->id,
            'windows_activation_key_consumed_at' => null, 'windows_activation_id' => null], 'central');
        $this->assertDatabaseCount(StandaloneInstallationAllocation::TABLE, 0, 'central');
        $this->assertDatabaseHas(ConnectedWindowsActivationGrant::TABLE, [
            'id' => $third['grant_id'], 'activation_id' => null, 'consumed_at_epoch' => null,
        ], 'central');
        $this->assertDatabaseHas('license_support_actions', ['action' => 'connected_windows_key_issued'], 'central');
    }

    private function release(Tenant $tenant, Subscription $subscription, ?EntitlementPolicy $policy = null): void
    {
        $policy ??= EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'desktop_only',
            'web' => false, 'desktop' => true, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_active_users' => 2, 'max_branches' => 1, 'max_windows_devices' => 1,
            'max_lan_terminals' => 0, 'max_android_devices' => 0, 'max_ios_devices' => 0,
            'offline_verification_seconds' => 3600, 'features' => [],
        ]);
        $id = (string) Str::ulid();
        $reference = (string) Str::ulid();
        $digest = HostedEntitlementPublication::reviewDigest($id, $tenant->id, $subscription->id, 0, $policy);
        $publication = HostedEntitlementPublication::request($id, $tenant->id, $subscription->id, 0, $policy, $digest);
        $central = DB::connection('central');
        $central->table('subscriptions')->where('id', $subscription->id)->update(['entitlement_snapshot' => json_encode($policy->toArray(), JSON_THROW_ON_ERROR)]);
        $central->table('hosted_entitlement_publication_candidates')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'subscription_id' => $subscription->id,
            'prior_active_revision' => 0, 'revision' => 1, 'review_digest' => $digest,
            'approval_reference_id' => $reference, 'state' => 'requested',
            'pending_policy' => json_encode($policy->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $now = new DateTimeImmutable('@'.now()->getTimestamp());
        $approval = new HostedRolloutApproval((new HostedRolloutPlanner($publication, null))->digest(), $reference, $now, $now->modify('+1 hour'));
        $ledger = app(HostedRolloutApprovalLedger::class);
        $ledger->recordInitial($publication, $approval, (string) Str::ulid(), $now);
        $tenant->run(function () use ($publication, $approval, $now): void {
            app(HostedTenantShadowInstaller::class)->installInitial($publication, $approval, $now);
            $shadow = new HostedRolloutStoreObservation(HostedRolloutPhase::ShadowInstalled, 0, 0, null, $publication->digest, hash('sha256', $publication->tenantQuotaCandidate()));
            $reservation = app(HostedCentralRolloutReservation::class)->holdInitial($publication, $approval, $shadow, $now);
            $centralHold = app(HostedCentralWriteHoldRehearsal::class);
            $centralHold->hold($publication, $reservation, $now);
            $evidence = new HostedRolloutStoreObservation(HostedRolloutPhase::Held, $reservation->epoch, 0, null, $reservation->publicationDigest);
            $fence = app(HostedTenantFenceReservation::class)->reserveInitial($publication, $evidence, $shadow, $approval, $now, true);
            $tenantHold = app(HostedTenantWriteHoldRehearsal::class);
            $tenantHold->hold($fence, $now);
            $tenantHold->promoteInitial($centralHold, $publication, $now);
            $tenantHold->confirmInitial($centralHold, $publication, $now);
            $tenantHold->releaseTenantInitial($centralHold, $publication, $now);
            $tenantHold->releaseCentralInitial($centralHold, $publication, $now);
        });
    }
}
