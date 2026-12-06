<?php

namespace Tests\Feature\Licensing;

use App\Models\LicenseActivation;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\SignedTokenVerifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LicenseActivationApiTest extends TestCase
{
    use RefreshDatabase;

    private Tenant $tenant;

    private Subscription $subscription;

    private string $plainTextKey;

    protected function setUp(): void
    {
        parent::setUp();

        $keyPair = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keyPair)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keyPair)),
        ]);

        $this->tenant = $this->createTenant([
            'name' => 'Kabul Pharmacy',
            'slug' => 'kabul',
        ]);

        $plan = Plan::query()->create([
            'name' => 'Standard',
            'code' => 'STANDARD',
            'price' => 1000,
            'billing_period' => 'monthly',
            'max_android_devices' => 1,
            'max_windows_devices' => 1,
            'max_branches' => 1,
            'offline_grace_days' => 7,
            'features' => ['advanced_reports', 'api_access'],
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

        $this->plainTextKey = app(LicenseKeyService::class)->rotate($this->subscription);
    }

    public function test_android_device_can_activate_and_receive_signed_offline_lease(): void
    {
        $response = $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '11111111-1111-4111-8111-111111111111',
            'device_name' => 'Samsung POS',
            'app_version' => '1.0.0',
        ])->assertOk();

        $response->assertJsonPath('data.tenant.id', $this->tenant->id)
            ->assertJsonPath('data.plan.code', 'STANDARD');

        $this->assertStringStartsWith('v1.', $response->json('data.lease_token'));

        $payload = app(SignedTokenVerifier::class)->verify(
            $response->json('data.lease_token'),
        );

        $this->assertSame(1, $payload['entitlement_version']);
        $this->assertSame('android', $payload['platform']);
        $this->assertSame(['advanced_reports', 'api_access'], $payload['entitlements']);
        $this->assertSame($payload['expires_at'], $payload['offline_valid_until']);
        $this->assertArrayHasKey('server_time', $payload);
        $this->assertArrayHasKey('subscription_expires_at', $payload);

        $this->assertDatabaseHas('license_activations', [
            'device_id' => '11111111-1111-4111-8111-111111111111',
            'revoked_at' => null,
        ]);
    }

    public function test_legacy_activation_and_refresh_cannot_bypass_a_committed_rollout_hold(): void
    {
        $device = '55555555-5555-4555-8555-555555555555';
        $token = $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => $device,
            'platform' => 'windows',
            'app_version' => '1.0.0',
        ])->assertOk()->json('data.lease_token');

        DB::connection('central')->table('hosted_central_rehearsal_holds')->insert([
            'subscription_id' => $this->subscription->id,
            'tenant_id' => $this->tenant->id,
            'publication_id' => '01J00000000000000000000001',
            'plan_digest' => str_repeat('a', 64),
        ]);

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '11111111-1111-4111-8111-111111111111',
            'platform' => 'android',
        ])->assertUnprocessable()->assertJsonValidationErrors('license_key');

        $this->withToken($token)->postJson('/api/v1/desktop/license/refresh', [
            'device_id' => $device,
            'app_version' => '1.0.1',
        ])->assertUnauthorized();

        $this->assertDatabaseCount('license_activations', 1);
        $this->assertDatabaseHas('license_activations', [
            'device_id' => $device,
            'app_version' => '1.0.0',
            'revoked_at' => null,
        ]);

        // A recorded release does not make the old plan-based issuer valid.
        DB::connection('central')->table('hosted_central_rehearsal_holds')
            ->where('subscription_id', $this->subscription->id)
            ->update(['released_confirmation_id' => '01J00000000000000000000002']);

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '22222222-2222-4222-8222-222222222222',
            'platform' => 'ios',
        ])->assertUnprocessable()->assertJsonValidationErrors('license_key');
        $this->assertDatabaseCount('license_activations', 1);
    }

    public function test_confirmation_without_hold_never_delegates_to_legacy_issuance(): void
    {
        DB::connection('central')->table('hosted_effective_publication_confirmations')->insert([
            'subscription_id' => $this->subscription->id,
            'tenant_id' => $this->tenant->id,
            'publication_id' => '01J00000000000000000000001',
            'confirmation_id' => '01J00000000000000000000002',
            'prior_active_revision' => 0,
            'revision' => 1,
            'review_digest' => str_repeat('b', 64),
            'effective_policy' => '{}',
        ]);

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '11111111-1111-4111-8111-111111111111',
        ])->assertUnprocessable()->assertJsonValidationErrors('license_key');

        $this->assertDatabaseCount('license_activations', 0);
    }

    public function test_plan_device_limit_blocks_second_android_device(): void
    {
        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '11111111-1111-4111-8111-111111111111',
        ])->assertOk();

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '22222222-2222-4222-8222-222222222222',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('device_id');
    }

    public function test_registered_device_does_not_change_platform_when_registering_again(): void
    {
        $android = '11111111-1111-4111-8111-111111111111';
        $ios = '22222222-2222-4222-8222-222222222222';
        $activate = fn (string $device, string $platform) => $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => $device,
            'platform' => $platform,
        ]);

        $activate($android, 'android')->assertOk();
        $activate($ios, 'ios')->assertOk();
        $activate($ios, 'android')->assertUnprocessable()->assertJsonValidationErrors('device_id');
        $activate($android, 'windows')->assertUnprocessable()->assertJsonValidationErrors('device_id');
        $this->assertDatabaseCount('license_activations', 2);
        $this->assertDatabaseHas('license_activations', ['device_id' => $ios, 'platform' => 'ios', 'revoked_at' => null]);
        $this->assertDatabaseHas('license_activations', ['device_id' => $android, 'platform' => 'android', 'revoked_at' => null]);
        $this->assertDatabaseHas('licenses', ['id' => $this->subscription->license->id, 'windows_activation_key_consumed_at' => null]);

        LicenseActivation::query()->where('device_id', $ios)->update(['revoked_at' => now()]);
        $activate($ios, 'windows')->assertUnprocessable()->assertJsonValidationErrors('device_id');
        $activate($ios, 'ios')->assertOk();
        $this->assertDatabaseHas('license_activations', ['device_id' => $ios, 'platform' => 'ios', 'revoked_at' => null]);
    }

    public function test_windows_device_has_separate_limit_and_records_desktop_metadata(): void
    {
        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '11111111-1111-4111-8111-111111111111',
            'platform' => 'android',
        ])->assertOk();

        $response = $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '33333333-3333-4333-8333-333333333333',
            'platform' => 'windows',
            'device_name' => 'Pharmacy Counter PC',
            'app_version' => '1.0.0',
            'device_model' => 'Dell OptiPlex',
            'os_version' => 'Windows 11 24H2',
            'build_number' => '26100',
        ])
            ->assertOk()
            ->assertJsonPath('data.plan.max_windows_devices', 1);

        $payload = app(SignedTokenVerifier::class)->verify(
            $response->json('data.lease_token'),
        );

        $this->assertSame('windows', $payload['platform']);
        $this->assertSame(['advanced_reports', 'api_access'], $payload['entitlements']);

        $this->assertDatabaseHas('license_activations', [
            'device_id' => '33333333-3333-4333-8333-333333333333',
            'platform' => 'windows',
            'device_name' => 'Pharmacy Counter PC',
            'app_version' => '1.0.0',
            'device_model' => 'Dell OptiPlex',
            'os_version' => 'Windows 11 24H2',
            'build_number' => '26100',
            'revoked_at' => null,
        ]);

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '44444444-4444-4444-8444-444444444444',
            'platform' => 'windows',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('license_key')
            ->assertJsonPath(
                'errors.license_key.0',
                'This Windows activation key has already been used. Contact Darmaltoon support to release or reassign the license.',
            );
    }

    public function test_windows_activation_key_is_one_time_even_for_the_same_pc(): void
    {
        $deviceId = '77777777-7777-4777-8777-777777777777';

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => $deviceId,
            'platform' => 'windows',
            'device_name' => 'One Time PC',
        ])->assertOk();

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => $deviceId,
            'platform' => 'windows',
            'device_name' => 'One Time PC',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('license_key');

        $license = $this->subscription->license()->firstOrFail();

        $this->assertNotNull($license->windows_activation_key_consumed_at);
        $this->assertNotNull($license->windows_activation_id);
    }

    public function test_invalid_or_inactive_subscription_cannot_activate(): void
    {
        $this->subscription->update(['status' => 'suspended']);

        $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '11111111-1111-4111-8111-111111111111',
        ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('license_key');
    }

    public function test_windows_activation_can_refresh_lease_without_resending_license_key(): void
    {
        $activation = $this->postJson('/api/v1/license/activate', [
            'license_key' => $this->plainTextKey,
            'device_id' => '55555555-5555-4555-8555-555555555555',
            'platform' => 'windows',
            'device_name' => 'Front Counter',
            'app_version' => '1.0.0',
        ])->assertOk();

        $leaseToken = $activation->json('data.lease_token');

        $refresh = $this->withToken($leaseToken)
            ->postJson('/api/v1/desktop/license/refresh', [
                'device_id' => '55555555-5555-4555-8555-555555555555',
                'device_name' => 'Front Counter',
                'app_version' => '1.0.1',
                'os_version' => 'Windows 11',
                'build_number' => '26100',
            ])
            ->assertOk()
            ->assertJsonPath('data.subscription_health', 'healthy')
            ->assertJsonPath('data.plan.code', 'STANDARD');

        $refreshedPayload = app(SignedTokenVerifier::class)->verify(
            $refresh->json('data.lease_token'),
            purpose: 'offline_lease',
        );

        $this->assertSame('windows', $refreshedPayload['platform']);
        $this->assertSame(
            ['advanced_reports', 'api_access'],
            $refreshedPayload['entitlements'],
        );

        $this->assertDatabaseHas('license_activations', [
            'device_id' => '55555555-5555-4555-8555-555555555555',
            'app_version' => '1.0.1',
            'os_version' => 'Windows 11',
            'build_number' => '26100',
            'revoked_at' => null,
        ]);

        $this->withToken($leaseToken)
            ->postJson('/api/v1/desktop/license/refresh', [
                'device_id' => '66666666-6666-4666-8666-666666666666',
            ])
            ->assertUnauthorized();
    }
}
