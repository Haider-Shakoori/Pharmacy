<?php

namespace Tests\Feature\Platform;

use App\Models\Business;
use App\Models\EntitlementConfigurationAudit;
use App\Models\License;
use App\Models\LicenseActivation;
use App\Models\LicenseSupportAction;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Subscriptions\ReleasedQuotaUsage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LicenseSecurityCenterTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_flags_keep_the_screen_hidden_even_for_allowlisted_active_administrators(): void
    {
        $admin = $this->admin();
        config(['license_security.read_admin_ids' => [$admin->id]]);

        $this->actingAs($admin, 'platform')
            ->get(route('platform.license-security.index'))->assertNotFound();
    }

    public function test_edit_scope_does_not_grant_read_access_and_inactive_admins_are_denied(): void
    {
        $admin = $this->admin();
        config([
            'entitlement_admin.enabled' => true,
            'entitlement_admin.customer_admin_ids' => [$admin->id],
            'license_security.read_enabled' => true,
        ]);

        $this->actingAs($admin, 'platform')
            ->get(route('platform.license-security.index'))->assertForbidden();

        config(['license_security.read_admin_ids' => [$admin->id]]);
        $admin->forceFill(['is_active' => false])->save();

        $this->get(route('platform.license-security.index'))->assertForbidden();
    }

    public function test_read_scope_only_shows_paginated_sanitized_audit_metadata_and_disables_caching(): void
    {
        $this->withoutVite();

        $admin = $this->admin();
        $target = (string) Str::ulid();
        $privateActorId = (string) Str::ulid();
        config([
            'entitlement_admin.enabled' => true,
            'license_security.read_enabled' => true,
            'license_security.read_admin_ids' => [$admin->id],
        ]);

        for ($revision = 1; $revision <= 26; $revision++) {
            EntitlementConfigurationAudit::query()->create([
                'platform_admin_id' => $privateActorId,
                'target_type' => 'plan',
                'target_id' => $target,
                'previous_revision' => $revision - 1,
                'new_revision' => $revision,
                'previous_edition' => 'private-unknown-edition',
                'new_edition' => 'web_only',
                'reason' => 'private-unknown-reason',
                'changed_fields' => ['private-raw-audit-field'],
            ]);
        }

        $response = $this->actingAs($admin, 'platform')->get(route('platform.license-security.index'))
            ->assertOk()->assertSee('Plan template')->assertSee('Web Only')
            ->assertDontSee($target)->assertDontSee($privateActorId)
            ->assertDontSee('private-unknown-edition')->assertDontSee('private-unknown-reason')
            ->assertDontSee('private-raw-audit-field')
            ->assertViewHas('audits', fn (Paginator $audits): bool => $audits->count() === 25 && $audits->hasMorePages());
        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));

        $this->get(route('platform.license-security.index', ['page' => 2]))->assertOk()
            ->assertViewHas('audits', fn (Paginator $audits): bool => $audits->count() === 1 && ! $audits->hasMorePages());
        $this->get(route('platform.license-security.index', ['page' => 1001]))->assertNotFound();
    }

    public function test_device_and_allocation_overview_aggregates_without_exposing_private_metadata(): void
    {
        $this->withoutVite();
        $admin = $this->admin();
        config([
            'entitlement_admin.enabled' => true,
            'license_security.read_enabled' => true,
            'license_security.read_admin_ids' => [$admin->id],
            'license_trial_review.enabled' => true,
        ]);

        $tenant = Tenant::query()->create(['status' => 'active', 'provisioning_status' => 'application_ready']);
        $business = Business::query()->create([
            'tenant_id' => $tenant->id,
            'pharmacy_name' => 'private-fixture-pharmacy',
            'slug' => 'private-fixture-pharmacy',
            'owner_email' => 'private-owner@example.test',
        ]);
        $plan = Plan::query()->create([
            'name' => 'Fixture', 'code' => 'SECURITY-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 0, 'max_windows_devices' => 0, 'max_branches' => 1,
            'offline_grace_days' => 0, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $subscription = Subscription::query()->create([
            'business_id' => $business->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        ]);
        $license = License::query()->create([
            'subscription_id' => $subscription->id, 'key_hash' => hash('sha256', 'fixture-key'),
            'key_hint' => 'private-key-hint', 'status' => 'active', 'generated_at' => now(),
        ]);
        $windowsId = (string) Str::uuid();
        $windowsActivation = LicenseActivation::query()->create([
            'license_id' => $license->id, 'device_id' => $windowsId, 'platform' => 'windows',
            'device_name' => 'private-device-name', 'activated_at' => now()->subDays(2),
        ]);
        LicenseActivation::query()->create([
            'license_id' => $license->id, 'device_id' => (string) Str::uuid(), 'platform' => 'ios',
            'activated_at' => now()->subDays(3), 'revoked_at' => now(),
        ]);
        LicenseActivation::query()->create([
            'license_id' => $license->id, 'device_id' => (string) Str::uuid(), 'platform' => 'private-unknown-platform',
            'activated_at' => now(),
        ]);
        $central = DB::connection('central');
        $central->table('license_device_keys')->insert([
            'activation_id' => $windowsActivation->id, 'algorithm' => 'ecdsa-p256',
            'fingerprint' => hash('sha256', 'fixture-public-key'), 'public_key' => 'private-fixture-key-material',
            'registered_at_epoch' => now()->getTimestamp(),
        ]);
        $central->table('standalone_installation_allocations')->insert([
            'id' => (string) Str::ulid(), 'subscription_id' => $subscription->id, 'device_id' => $windowsId,
            'max_active_users' => 4, 'max_branches' => 2, 'max_lan_terminals' => 3,
            'reserved_at_epoch' => now()->getTimestamp(),
        ]);
        $central->table('license_trial_history')->insert([
            'tenant_id' => $tenant->id, 'subscription_id' => $subscription->id,
            'started_epoch' => now()->subDay()->getTimestamp(), 'ends_epoch' => now()->addDays(6)->getTimestamp(),
        ]);
        $central->table('license_trial_reviews')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => $tenant->id, 'kind' => 'registration_alias',
            'digest' => hash('sha256', 'private-trial-evidence'), 'status' => 'pending', 'created_epoch' => now()->getTimestamp(),
        ]);
        foreach (['device_revoked', 'private-unknown-action'] as $action) {
            LicenseSupportAction::query()->create([
                'license_id' => $license->id, 'platform_admin_id' => $admin->id, 'action' => $action,
                'metadata' => ['private' => 'private-audit-secret'],
            ]);
        }

        $route = route('platform.license-security.index');
        $this->actingAs($admin, 'platform')->get($route)->assertOk()
            ->assertDontSee('data-released-quota-usage', false)
            ->assertViewHas('devicePlatforms', [
                'windows' => ['active' => 1, 'revoked' => 0, 'enrolled' => 1],
                'android' => ['active' => 0, 'revoked' => 0, 'enrolled' => 0],
                'ios' => ['active' => 0, 'revoked' => 1, 'enrolled' => 0],
                'other' => ['active' => 1, 'revoked' => 0, 'enrolled' => 0],
            ])
            ->assertViewHas('allocationSummary', ['installations' => 1, 'users' => 4, 'branches' => 2, 'lan' => 3])
            ->assertViewHas('trialSummary', static fn ($value): bool => $value === null)->assertDontSee(__('license_security.trial_reviews'))
            ->assertSee(__('license_security.action_device_revoked'))
            ->assertDontSee($windowsId)->assertDontSee('private-fixture-key-material')->assertDontSee('private-key-hint')
            ->assertDontSee('private-device-name')->assertDontSee('private-unknown-platform')
            ->assertDontSee('private-audit-secret')->assertDontSee('private-unknown-action')
            ->assertDontSee('private-owner@example.test')->assertDontSee('private-fixture-pharmacy');

        config(['license_trial_review.admin_ids' => [$admin->id]]);
        $this->get($route)->assertOk()
            ->assertViewHas('trialSummary', ['trials_recorded' => 1, 'trials_pending_review' => 1])
            ->assertSee(__('license_security.trials_pending_review'));

        // A second subscription must contribute nothing to the selected view.
        $otherTenant = Tenant::query()->create(['status' => 'active', 'provisioning_status' => 'application_ready']);
        $otherBusiness = Business::query()->create([
            'tenant_id' => $otherTenant->id, 'pharmacy_name' => 'Other fixture',
            'slug' => 'other-security-fixture', 'owner_email' => 'other-owner@example.test',
        ]);
        $otherSubscription = Subscription::query()->create([
            'business_id' => $otherBusiness->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
        ]);
        $otherLicense = License::query()->create([
            'subscription_id' => $otherSubscription->id, 'key_hash' => hash('sha256', 'other-fixture-key'),
            'key_hint' => 'other-hint', 'status' => 'active', 'generated_at' => now(),
        ]);
        LicenseActivation::query()->create([
            'license_id' => $otherLicense->id, 'device_id' => (string) Str::uuid(), 'platform' => 'android',
            'activated_at' => now(),
        ]);
        $central->table('standalone_installation_allocations')->insert([
            'id' => (string) Str::ulid(), 'subscription_id' => $otherSubscription->id, 'device_id' => (string) Str::uuid(),
            'max_active_users' => 99, 'max_branches' => 20, 'max_lan_terminals' => 30,
            'reserved_at_epoch' => now()->getTimestamp(),
        ]);
        $central->table('license_trial_history')->insert([
            'tenant_id' => $otherTenant->id, 'subscription_id' => $otherSubscription->id,
            'started_epoch' => now()->subDay()->getTimestamp(), 'ends_epoch' => now()->addDays(6)->getTimestamp(),
        ]);
        $central->table('license_trial_reviews')->insert([
            'id' => (string) Str::ulid(), 'tenant_id' => $otherTenant->id, 'kind' => 'registration_alias',
            'digest' => hash('sha256', 'other-trial-evidence'), 'status' => 'pending', 'created_epoch' => now()->getTimestamp(),
        ]);
        LicenseSupportAction::query()->create([
            'license_id' => $otherLicense->id, 'platform_admin_id' => $admin->id, 'action' => 'force_sign_out',
            'metadata' => ['private' => 'other-private-secret'],
        ]);
        LicenseSupportAction::query()->create([
            'license_id' => $license->id, 'platform_admin_id' => $admin->id, 'action' => 'released_device_revoked',
            'metadata' => ['private' => 'released-private-secret'],
        ]);
        foreach ([$subscription, $otherSubscription] as $target) {
            EntitlementConfigurationAudit::query()->create([
                'platform_admin_id' => $admin->id, 'target_type' => 'subscription',
                'target_id' => $target->id, 'previous_revision' => 1, 'new_revision' => 2,
                'previous_edition' => 'web_only', 'new_edition' => 'web_only',
                'reason' => 'fixture', 'changed_fields' => [],
            ]);
        }

        $scoped = route('platform.license-security.index', ['subscription_id' => $subscription->id]);
        $this->get($scoped)->assertOk()
            ->assertViewHas('subscriptionScope', $subscription->id)
            ->assertViewHas('releasedUsage', static fn ($value): bool => $value === null)
            ->assertSee(__('released_quota.unverified'))
            ->assertSee(__('license_security.offline_lease_note'))
            ->assertViewHas('registrationCount', 2)
            ->assertViewHas('devicePlatforms', fn (array $platforms): bool => $platforms['android']['active'] === 0)
            ->assertViewHas('allocationSummary', ['installations' => 1, 'users' => 4, 'branches' => 2, 'lan' => 3])
            ->assertViewHas('trialSummary', ['trials_recorded' => 1, 'trials_pending_review' => 1])
            ->assertViewHas('audits', fn (Paginator $audits): bool => $audits->count() === 1)
            ->assertSee(__('license_security.action_released_device_revoked'))
            ->assertDontSee(__('license_security.action_force_sign_out'))
            ->assertDontSee('other-private-secret')->assertDontSee('released-private-secret');
        $this->assertFalse(tenancy()->initialized);
        $this->assertNull(app(ReleasedQuotaUsage::class)->read($otherTenant, $subscription));
        $this->assertFalse(tenancy()->initialized);
        $this->get(route('platform.license-security.index', ['subscription_id' => (string) Str::ulid()]))->assertNotFound();
        $this->get(route('platform.license-security.index', ['subscription_id' => 'invalid']))->assertNotFound();
        config(['license_security.read_admin_ids' => []]);
        $this->get($scoped)->assertForbidden();
    }

    public function test_released_revocation_requires_explicit_authority_and_confirmation_and_keeps_capacity_reserved(): void
    {
        $admin = $this->admin();
        $plan = Plan::query()->create([
            'name' => 'Fixture', 'code' => 'REVOCATION-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 0, 'max_windows_devices' => 2, 'max_branches' => 1,
            'offline_grace_days' => 0, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $fixture = function (string $slug) use ($plan): array {
            $tenant = Tenant::query()->create(['status' => 'active', 'provisioning_status' => 'application_ready']);
            $business = Business::query()->create([
                'tenant_id' => $tenant->id, 'pharmacy_name' => $slug,
                'slug' => $slug, 'owner_email' => $slug.'@example.test',
            ]);
            $subscription = Subscription::query()->create([
                'business_id' => $business->id, 'plan_id' => $plan->id, 'status' => 'active',
                'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(),
            ]);
            $license = License::query()->create([
                'subscription_id' => $subscription->id, 'key_hash' => hash('sha256', $slug),
                'key_hint' => 'fixture', 'status' => 'active', 'generated_at' => now(),
            ]);
            $activation = LicenseActivation::query()->create([
                'license_id' => $license->id, 'device_id' => (string) Str::uuid(), 'platform' => 'windows',
                'activated_at' => now()->subDay(), 'session_version' => 4,
                'current_user_email' => 'private-staff@example.test', 'session_expires_at' => now()->addHour(),
            ]);

            return [$subscription, $license, $activation];
        };

        [$subscription, $license, $activation] = $fixture('revocation-one');
        [, , $otherActivation] = $fixture('revocation-two');
        $central = DB::connection('central');
        $allocationId = (string) Str::ulid();
        $central->table('standalone_installation_allocations')->insert([
            'id' => $allocationId, 'subscription_id' => $subscription->id, 'device_id' => $activation->device_id,
            'max_active_users' => 4, 'max_branches' => 1, 'max_lan_terminals' => 2,
            'reserved_at_epoch' => now()->getTimestamp(),
        ]);
        $allocation = (array) $central->table('standalone_installation_allocations')->where('id', $allocationId)->first();
        $url = route('platform.license-security.device-revoke', [$subscription, $activation]);
        $payload = ['confirm' => true, 'reason' => 'device_lost'];
        $this->actingAs($admin, 'platform')->postJson($url, $payload)->assertNotFound();
        config(['entitlement_admin.enabled' => true, 'license_security.write_enabled' => true]);
        $this->postJson($url, $payload)->assertForbidden();
        config(['license_security.write_admin_ids' => [$admin->id]]);
        $this->postJson($url, ['reason' => 'device_lost'])->assertUnprocessable();
        $this->postJson($url, ['confirm' => true, 'reason' => 'unapproved'])->assertUnprocessable();
        $this->postJson(route('platform.license-security.device-revoke', [$subscription, $otherActivation]), $payload)->assertNotFound();
        $this->assertNull($activation->fresh()->revoked_at);
        $this->assertNull($otherActivation->fresh()->revoked_at);
        $this->assertSame(0, LicenseSupportAction::query()->count());

        $this->postJson($url, $payload)->assertOk()->assertJsonPath('data.offline_capacity_retained', true);
        $first = $activation->fresh();
        $this->assertNotNull($first->revoked_at);
        $this->assertSame(5, $first->session_version);
        $this->assertNull($first->current_user_email);
        $this->assertNull($first->session_expires_at);
        $this->assertNull($otherActivation->fresh()->revoked_at);
        $this->assertSame($allocation, (array) $central->table('standalone_installation_allocations')->where('id', $allocationId)->first());
        $event = LicenseSupportAction::query()->sole();
        $this->assertSame($license->id, $event->license_id);
        $this->assertSame($activation->id, $event->license_activation_id);
        $this->assertSame(['reason_code' => 'device_lost', 'platform' => 'windows'], $event->metadata);

        // Browser retries preserve the original revocation and audit record.
        $this->post($url, ['confirm' => '1', 'reason' => 'customer_request'])
            ->assertRedirect(route('platform.licenses.show', $subscription));
        $this->assertSame(5, $activation->fresh()->session_version);
        $this->assertTrue($first->revoked_at->equalTo($activation->fresh()->revoked_at));
        $this->assertSame(1, LicenseSupportAction::query()->count());
    }

    private function admin(): PlatformAdmin
    {
        return PlatformAdmin::query()->create([
            'name' => 'Security test administrator',
            'email' => 'security-center@example.test',
            'password' => 'fixture-password',
            'is_active' => true,
        ]);
    }
}
