<?php

namespace Tests\Feature\Desktop;

use App\Models\Branch;
use App\Models\BranchStockTransfer;
use App\Models\Medicine;
use App\Models\Plan;
use App\Models\ProductBatch;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\Branches\BranchAssignmentService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Settings\PharmacySettings;
use App\Support\Tenancy\TenantContext;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Tests\TestCase;

class DesktopSessionApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Subscription $subscription;

    private string $licenseKey;

    protected function setUp(): void
    {
        parent::setUp();

        $keyPair = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keyPair)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
        ]);

        $this->tenant = $this->createTenant([
            'name' => 'Desktop Pharmacy',
            'slug' => 'desktop-pharmacy',
        ]);

        $plan = Plan::query()->create([
            'name' => 'Standard',
            'code' => 'STANDARD',
            'price' => 1000,
            'billing_period' => 'monthly',
            'max_android_devices' => 1,
            'max_windows_devices' => 2,
            'max_branches' => 1,
            'offline_grace_days' => 7,
            'features' => ['advanced_reports'],
            'is_active' => true,
            'sort_order' => 1,
        ]);

        $this->subscription = Subscription::query()->create([
            'business_id' => $this->tenant->business->id,
            'plan_id' => $plan->id,
            'status' => 'active',
            'starts_at' => now()->subDay(),
            'ends_at' => now()->addMonth(),
            'auto_renew' => false,
        ]);

        $this->licenseKey = app(LicenseKeyService::class)->rotate($this->subscription);
    }

    public function test_owner_can_login_with_windows_lease_and_receive_signed_rbac_snapshot(): void
    {
        app(RbacProvisioner::class)->provisionOwner(
            $this->tenant,
            'Owner',
            'owner@example.test',
            'secret-password',
        );

        $deviceId = '11111111-1111-4111-8111-111111111111';
        $lease = $this->activateWindows($deviceId);

        $response = $this->withToken($lease)
            ->postJson('/api/v1/desktop/session/login', [
                'device_id' => $deviceId,
                'email' => 'owner@example.test',
                'password' => 'secret-password',
            ])
            ->assertOk()
            ->assertJsonPath('data.user.email', 'owner@example.test')
            ->assertJsonPath('data.user.roles.0', 'owner')
            ->assertJsonPath('data.subscription_health', 'healthy');

        $this->assertContains('users.manage', $response->json('data.user.permissions'));
        $this->assertContains('pos.sell', $response->json('data.user.permissions'));

        $payload = app(SignedTokenVerifier::class)->verify(
            $response->json('data.access_token'),
            purpose: 'desktop_access',
        );

        $this->assertSame($deviceId, $payload['device_id']);
        $this->assertSame((string) $this->tenant->id, (string) $payload['tenant_id']);
        $this->assertContains('owner', $payload['roles']);
        $this->assertContains('daily_closing.reopen', $payload['permissions']);
        $this->assertSame(1, $payload['session_version']);
        $this->assertFalse($payload['native_walk_in_adjustment_v1']);

        $this->assertDatabaseHas('license_activations', [
            'device_id' => $deviceId,
            'current_user_email' => 'owner@example.test',
            'current_user_name' => 'Owner',
            'session_version' => 1,
        ]);
    }

    public function test_signed_desktop_adjustment_capability_requires_rollout_and_tenant_policy(): void
    {
        app(RbacProvisioner::class)->provisionOwner($this->tenant, 'Owner', 'owner@example.test', 'secret-password');
        $deviceId = '11111111-1111-4111-8111-111111111111';
        $lease = $this->activateWindows($deviceId);
        $login = function () use ($lease, $deviceId): array {
            $token = $this->withToken($lease)->postJson('/api/v1/desktop/session/login', [
                'device_id' => $deviceId, 'email' => 'owner@example.test', 'password' => 'secret-password',
            ])->assertOk()->json('data.access_token');

            return app(SignedTokenVerifier::class)->verify($token, purpose: 'desktop_access');
        };
        $this->assertFalse($login()['native_walk_in_adjustment_v1']);
        config(['pharmacy.native_walk_in_adjustment_v1' => true]);
        $this->assertFalse($login()['native_walk_in_adjustment_v1']);
        $this->tenant->run(fn () => app(PharmacySettings::class)->record($this->tenant)->update(['sales_policy' => ['allow_walk_in_total_override' => true]]));
        $this->assertTrue($login()['native_walk_in_adjustment_v1']);
        config(['pharmacy.native_walk_in_adjustment_v1' => false]);
        $this->assertFalse($login()['native_walk_in_adjustment_v1']);
    }

    public function test_invalid_password_is_rejected_without_changing_activation(): void
    {
        app(RbacProvisioner::class)->provisionOwner(
            $this->tenant,
            'Owner',
            'owner@example.test',
            'correct-password',
        );

        $deviceId = '22222222-2222-4222-8222-222222222222';
        $lease = $this->activateWindows($deviceId);

        $this->withToken($lease)
            ->postJson('/api/v1/desktop/session/login', [
                'device_id' => $deviceId,
                'email' => 'owner@example.test',
                'password' => 'wrong-password',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('email');

        $this->assertDatabaseHas('license_activations', [
            'device_id' => $deviceId,
            'platform' => 'windows',
            'revoked_at' => null,
        ]);
    }

    public function test_desktop_session_is_bound_to_the_activated_windows_installation(): void
    {
        app(RbacProvisioner::class)->provisionOwner(
            $this->tenant,
            'Owner',
            'owner@example.test',
            'secret-password',
        );

        $lease = $this->activateWindows('33333333-3333-4333-8333-333333333333');

        $this->withToken($lease)
            ->postJson('/api/v1/desktop/session/login', [
                'device_id' => '44444444-4444-4444-8444-444444444444',
                'email' => 'owner@example.test',
                'password' => 'secret-password',
            ])
            ->assertUnauthorized();
    }

    public function test_online_session_refresh_picks_up_changed_roles_and_permissions(): void
    {
        $roles = app(RbacProvisioner::class)->ensureForTenant($this->tenant);

        $user = app(TenantContext::class)->run($this->tenant, function () use ($roles): User {
            $user = User::query()->create([
                'name' => 'Cashier',
                'email' => 'cashier@example.test',
                'password' => Hash::make('secret-password'),
                'is_active' => true,
            ]);
            $user->roles()->sync([$roles['cashier']->id]);

            return $user;
        });

        $deviceId = '55555555-5555-4555-8555-555555555555';
        $lease = $this->activateWindows($deviceId);

        $login = $this->withToken($lease)
            ->postJson('/api/v1/desktop/session/login', [
                'device_id' => $deviceId,
                'email' => 'cashier@example.test',
                'password' => 'secret-password',
            ])
            ->assertOk();

        $this->assertContains('pos.sell', $login->json('data.user.permissions'));
        $this->assertNotContains('inventory.adjust', $login->json('data.user.permissions'));

        app(TenantContext::class)->run($this->tenant, function () use ($user, $roles): void {
            $user->roles()->sync([$roles['inventory']->id]);
        });

        $refresh = $this->withToken($login->json('data.access_token'))
            ->postJson('/api/v1/desktop/session/refresh', [
                'device_id' => $deviceId,
            ])
            ->assertOk();

        $this->assertContains('inventory.adjust', $refresh->json('data.user.permissions'));
        $this->assertNotContains('pos.sell', $refresh->json('data.user.permissions'));
    }

    public function test_branch_grant_is_opt_in_and_bound_to_the_exact_login_lease_and_current_assignment(): void
    {
        $main = app(InventoryProvisioner::class)->ensureDefaults($this->tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($this->tenant, 'Owner', 'owner@example.test', 'secret-password');
        $user = $this->tenant->run(function () use ($main, $owner): User {
            $cashier = User::query()->create(['name' => 'Cashier', 'email' => 'cashier@example.test',
                'password' => Hash::make('secret-password'), 'is_active' => true]);
            app(BranchAssignmentService::class)->saveDraft($owner, $cashier, 'assigned', [$main->branch_id]);

            return $cashier;
        });

        $deviceId = '11111111-1111-4111-8111-111111111111';
        $lease = $this->activateWindows($deviceId);
        $login = fn (string $email): string => $this->withToken($lease)
            ->postJson('/api/v1/desktop/session/login', [
                'device_id' => $deviceId, 'email' => $email, 'password' => 'secret-password',
            ])->assertOk()->json('data.access_token');
        $access = $login('cashier@example.test');
        $route = '/api/v1/desktop/access/branch-scope';

        $this->withToken($access)->getJson($route, ['X-Darmaltoon-Activation-Lease' => $lease])
            ->assertOk()->assertJsonPath('data.offline_authorized', false)->assertJsonMissingPath('data.offline_grant');
        config(['pharmacy.branch_management.desktop_offline_grants' => true]);
        $this->withToken($access)->getJson($route)
            ->assertOk()->assertJsonPath('data.offline_authorized', false)->assertJsonMissingPath('data.offline_grant');

        $first = $this->withToken($access)->getJson($route, ['X-Darmaltoon-Activation-Lease' => $lease])
            ->assertOk()->assertJsonPath('data.offline_authorized', true);
        $claims = app(SignedTokenVerifier::class)->verify($first->json('data.offline_grant'), purpose: 'desktop_branch_offline');
        $this->assertSame((string) $user->id, $claims['user_id']);
        $this->assertSame($deviceId, $claims['device_id']);
        $this->assertSame(hash('sha256', $access), $claims['session_sha256']);
        $this->assertSame(hash('sha256', $lease), $claims['activation_lease_sha256']);
        $this->assertSame([$main->branch_id], $claims['branch_ids']);
        $this->assertSame([['id' => $main->id, 'branch_id' => $main->branch_id]], $claims['locations']);
        $this->assertSame($first->json('data.revision'), $claims['revision']);
        $this->assertLessThanOrEqual(900, $claims['expires_at'] - $claims['issued_at']);

        $this->withToken($access)->getJson($route, ['X-Darmaltoon-Activation-Lease' => $access])->assertUnauthorized();
        $login('owner@example.test');
        $this->withToken($access)->getJson($route, ['X-Darmaltoon-Activation-Lease' => $lease])->assertUnauthorized();
    }

    public function test_branch_grant_expires_while_the_windows_license_lease_remains_valid(): void
    {
        app(InventoryProvisioner::class)->ensureDefaults($this->tenant);
        app(RbacProvisioner::class)->provisionOwner($this->tenant, 'Owner', 'owner@example.test', 'secret-password');
        config(['pharmacy.branch_management.desktop_offline_grants' => true]);

        $device = '11111111-1111-4111-8111-111111111111';
        $lease = $this->activateWindows($device);
        $access = $this->withToken($lease)->postJson('/api/v1/desktop/session/login', [
            'device_id' => $device,
            'email' => 'owner@example.test',
            'password' => 'secret-password',
        ])->assertOk()->json('data.access_token');
        $grant = $this->withToken($access)->getJson('/api/v1/desktop/access/branch-scope', [
            'X-Darmaltoon-Activation-Lease' => $lease,
        ])->assertOk()->assertJsonPath('data.offline_authorized', true)->json('data.offline_grant');

        $verifier = app(SignedTokenVerifier::class);
        $claims = $verifier->verify($grant, purpose: 'desktop_branch_offline');
        $leaseClaims = $verifier->verify($lease, purpose: 'offline_lease');
        $this->assertGreaterThan($claims['expires_at'], $leaseClaims['expires_at']);

        $this->travelTo(now()->setTimestamp($claims['expires_at'] - 1), function () use ($verifier, $grant, $claims): void {
            $this->assertSame($claims, $verifier->verify($grant, purpose: 'desktop_branch_offline'));
        });

        $this->travelTo(now()->setTimestamp($claims['expires_at']), function () use ($verifier, $grant, $lease, $leaseClaims): void {
            $this->assertSame($leaseClaims, $verifier->verify($lease, purpose: 'offline_lease'));
            $this->expectException(AuthenticationException::class);
            $this->expectExceptionMessage('has expired');
            $verifier->verify($grant, purpose: 'desktop_branch_offline');
        });
    }

    public function test_branch_read_models_require_explicit_preview_and_exact_current_scope(): void
    {
        $main = app(InventoryProvisioner::class)->ensureDefaults($this->tenant);
        app(RbacProvisioner::class)->provisionOwner($this->tenant, 'Owner', 'owner@example.test', 'secret-password');
        $device = '11111111-1111-4111-8111-111111111111';
        $lease = $this->activateWindows($device);
        $access = $this->withToken($lease)->postJson('/api/v1/desktop/session/login', [
            'device_id' => $device,
            'email' => 'owner@example.test',
            'password' => 'secret-password',
        ])->assertOk()->json('data.access_token');

        $base = '/api/v1/desktop/branches/'.$main->branch_id;
        $date = today()->toDateString();
        $report = $base.'/financial-report?from='.$date.'&to='.$date;
        $this->withToken($access)->getJson($report)->assertNotFound();
        config(['pharmacy.branch_management.desktop_read_models' => true]);
        $this->getJson($report)->assertForbidden();
        $scope = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $scope)->getJson($report)->assertOk()
            ->assertJsonPath('data.branch_id', $main->branch_id)
            ->assertJsonPath('data.scope_revision', $scope)
            ->assertJsonCount(1, 'data.rows');
        $this->getJson($base.'/transfers')->assertOk()->assertJsonCount(0, 'data.rows');
        $this->getJson('/api/v1/desktop/branches/'.(string) Str::ulid().'/transfers')->assertForbidden();
    }

    public function test_branch_transfer_command_is_selected_location_scoped_and_replay_safe(): void
    {
        $main = app(InventoryProvisioner::class)->ensureDefaults($this->tenant);
        app(RbacProvisioner::class)->provisionOwner($this->tenant, 'Owner', 'owner@example.test', 'secret-password');
        [$destination, $batch] = $this->tenant->run(function () use ($main): array {
            $branch = Branch::query()->create(['name' => 'Other branch', 'code' => 'B2', 'is_active' => true]);
            $location = $branch->locations()->create(['name' => 'Other stock', 'code' => 'MAIN', 'kind' => 'store', 'is_active' => true]);
            $medicine = Medicine::query()->create(['medicine_code' => 'M1', 'brand_name' => 'Fixture Medicine', 'sale_unit' => 'tablet']);
            $product = ProductBatch::query()->create([
                'medicine_id' => $medicine->id, 'branch_id' => $main->branch_id, 'stock_location_id' => $main->id,
                'batch_number' => 'L1', 'batch_key' => 'L1', 'status' => 'active',
                'received_quantity' => 10, 'available_quantity' => 10, 'purchase_cost' => 3, 'sale_price' => 5,
            ]);

            return [$location, $product];
        });
        $device = '11111111-1111-4111-8111-111111111111';
        $lease = $this->activateWindows($device);
        $access = $this->withToken($lease)->postJson('/api/v1/desktop/session/login', [
            'device_id' => $device, 'email' => 'owner@example.test', 'password' => 'secret-password',
        ])->assertOk()->json('data.access_token');
        $input = [
            'action_key' => 'transfer-synthetic',
            'source_location_id' => $main->id,
            'destination_location_id' => $destination->id,
            'lines' => [['source_batch_id' => $batch->id, 'quantity' => '1']],
        ];
        $route = '/api/v1/desktop/branches/'.$main->branch_id.'/transfers';
        $this->withToken($access)->postJson($route, $input)->assertNotFound();
        config(['pharmacy.branch_management.desktop_transfer_commands' => true]);
        $this->postJson($route, $input)->assertForbidden();
        $revision = $this->getJson('/api/v1/desktop/access/branch-scope')->assertOk()->json('data.revision');
        $this->withHeader('X-Darmaltoon-Branch-Scope', $revision)
            ->postJson('/api/v1/desktop/branches/'.$destination->branch_id.'/transfers', $input)->assertForbidden();
        $first = $this->postJson($route, $input)->assertOk()->assertJsonPath('data.status', 'requested')->json('data.id');
        $this->postJson($route, $input)->assertOk()->assertJsonPath('data.id', $first);
        $this->assertSame(1, $this->tenant->run(fn (): int => BranchStockTransfer::query()->count()));
        $this->getJson($route.'/'.$first)->assertNotFound();
        config(['pharmacy.branch_management.desktop_read_models' => true]);
        $this->getJson($route.'/'.$first)->assertOk()
            ->assertJsonPath('data.branch_id', $main->branch_id)
            ->assertJsonPath('data.side', 'outbound')
            ->assertJsonPath('data.lines.0.medicine_name', 'Fixture Medicine')
            ->assertJsonPath('data.lines.0.quantity', '1.0000')
            ->assertJsonPath('data.lines.0.received_quantity', '0.0000')
            ->assertJsonMissingPath('data.destination_location_id')
            ->assertJsonMissingPath('data.lines.0.source_batch_id')
            ->assertJsonMissingPath('data.lines.0.purchase_cost');
        $this->getJson('/api/v1/desktop/branches/'.$destination->branch_id.'/transfers/'.$first)
            ->assertOk()->assertJsonPath('data.side', 'inbound');
        $this->getJson($route.'/'.(string) Str::ulid())->assertNotFound();
    }

    private function activateWindows(string $deviceId): string
    {
        return $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->licenseKey,
            'device_id' => $deviceId,
            'platform' => 'windows',
            'device_name' => 'Pharmacy Counter',
        ])
            ->assertOk()
            ->json('data.lease_token');
    }
}
