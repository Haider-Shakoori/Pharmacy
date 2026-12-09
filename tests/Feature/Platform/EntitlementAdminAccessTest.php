<?php

namespace Tests\Feature\Platform;

use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class EntitlementAdminAccessTest extends TestCase
{
    use RefreshDatabase;

    public function test_flag_is_disabled_by_default_even_for_an_allowlisted_admin(): void
    {
        [$plan, $admin] = $this->fixtures();
        config(['entitlement_admin.plan_admin_ids' => [$admin->id]]);
        $this->actingAs($admin, 'platform')->get(route('platform.entitlements.plans.edit', $plan))->assertNotFound();
        $this->put(route('platform.entitlements.plans.update', $plan), [])->assertNotFound();
    }

    public function test_plan_scope_does_not_grant_access_to_customer_configuration(): void
    {
        [$plan, $admin, $tenant] = $this->fixtures();
        config(['entitlement_admin.enabled' => true, 'entitlement_admin.plan_admin_ids' => [$admin->id]]);
        $this->actingAs($admin, 'platform')->get(route('platform.entitlements.plans.edit', $plan))
            ->assertOk()->assertSee('No template has been configured.');
        $this->get(route('platform.entitlements.customers.edit', $tenant))->assertForbidden();
        $this->put(route('platform.entitlements.customers.update', $tenant), [])->assertForbidden();
    }

    public function test_allowed_plan_admin_can_save_a_staged_template_without_changing_existing_contracts(): void
    {
        [$plan, $admin, , $subscription] = $this->fixtures();
        config(['entitlement_admin.enabled' => true, 'entitlement_admin.plan_admin_ids' => [$admin->id]]);
        $update = route('platform.entitlements.plans.update', $plan);
        $edit = route('platform.entitlements.plans.edit', $plan);

        $this->actingAs($admin, 'platform')
            ->put($update, $this->webOnly() + ['confirmed' => '1', 'price' => 1])
            ->assertRedirect($edit)
            ->assertSessionHasNoErrors();

        $this->get($edit)->assertOk()
            ->assertSee('Saved: Web Only, revision 1.')
            ->assertSee('These settings are staged only.');

        $savedPlan = $plan->fresh();
        $template = json_decode($savedPlan->getRawOriginal('entitlement_template'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('web_only', $template['edition']);
        $this->assertSame(1, $template['entitlement_version']);
        $this->assertSame($plan->getRawOriginal('price'), $savedPlan->getRawOriginal('price'));
        $this->assertNull($subscription->fresh()->getRawOriginal('entitlement_snapshot'));
    }

    public function test_allowlisted_admin_access_ends_when_admin_is_deactivated(): void
    {
        [$plan, $admin] = $this->fixtures();
        config(['entitlement_admin.enabled' => true, 'entitlement_admin.plan_admin_ids' => [$admin->id]]);
        $admin->forceFill(['is_active' => false])->save();
        $this->actingAs($admin, 'platform')->put(route('platform.entitlements.plans.update', $plan), [])->assertForbidden();
    }

    public function test_customer_edit_shows_legacy_status_and_put_requires_explicit_confirmation(): void
    {
        [$plan, $admin, $tenant, $subscription] = $this->fixtures();
        config(['entitlement_admin.enabled' => true, 'entitlement_admin.customer_admin_ids' => [$admin->id]]);
        $edit = route('platform.entitlements.customers.edit', $tenant);
        $update = route('platform.entitlements.customers.update', $tenant);
        $this->actingAs($admin, 'platform')->get($edit)->assertOk()->assertSee('Legacy contract unchanged.');
        $this->from($edit)->put($update, $this->webOnly())->assertRedirect($edit)->assertSessionHasErrors('confirmed');
        $this->assertNull($subscription->fresh()->getRawOriginal('entitlement_snapshot'));
    }

    public function test_customer_submit_cannot_change_plan_status_expiration_or_billing_fields(): void
    {
        [$plan, $admin, $tenant, $subscription] = $this->fixtures();
        config(['entitlement_admin.enabled' => true, 'entitlement_admin.customer_admin_ids' => [$admin->id]]);
        $payload = $this->webOnly() + ['confirmed' => '1', 'price' => 0, 'ends_at' => '2100-12-31', 'status' => 'active'];
        $this->actingAs($admin, 'platform')->put(route('platform.entitlements.customers.update', $tenant), $payload)->assertRedirect();
        $updated = $subscription->fresh();
        $this->assertNotNull($updated->getRawOriginal('entitlement_snapshot'));
        $this->assertSame($subscription->getRawOriginal('status'), $updated->getRawOriginal('status'));
        $this->assertSame($subscription->getRawOriginal('ends_at'), $updated->getRawOriginal('ends_at'));
        $this->assertSame($plan->getRawOriginal('price'), $plan->fresh()->getRawOriginal('price'));
        $this->assertSame($plan->id, $updated->plan_id);
        $this->assertNull($updated->license);
    }

    public function test_paid_subscription_uses_paid_end_even_with_a_previous_trial_end(): void
    {
        [, $admin, $tenant, $subscription] = $this->fixtures();
        $subscription->forceFill(['status' => 'active', 'trial_ends_at' => '2026-11-01'])->save();
        config(['entitlement_admin.enabled' => true, 'entitlement_admin.customer_admin_ids' => [$admin->id]]);
        $this->actingAs($admin, 'platform')->get(route('platform.entitlements.customers.edit', $tenant))
            ->assertOk()->assertSee('2027-12-05')->assertDontSee('2026-11-01');
    }

    private function fixtures(): array
    {
        $this->withoutVite();
        $admin = PlatformAdmin::query()->create([
            'name' => 'Platform Admin', 'email' => 'entitlements@example.test',
            'password' => 'password', 'is_active' => true,
        ]);
        $plan = Plan::query()->create([
            'name' => 'Testing', 'code' => 'ENTITLEMENT-ADMIN-TEST', 'price' => 5000, 'billing_period' => 'yearly',
            'max_branches' => 1, 'offline_grace_days' => 7, 'is_active' => true, 'sort_order' => 10,
        ]);
        $tenant = $this->createTenant(['name' => 'Test Pharmacy', 'slug' => 'entitlement-admin-test']);
        $subscription = Subscription::query()->create([
            'business_id' => $tenant->business->id, 'plan_id' => $plan->id, 'status' => 'pending',
            'starts_at' => '2026-12-05', 'ends_at' => '2027-12-05',
        ]);

        return [$plan, $admin, $tenant, $subscription];
    }

    private function webOnly(): array
    {
        return [
            'edition' => 'web_only', 'web' => '1', 'desktop' => '0', 'mobile' => '0', 'desktop_cloud_sync' => '0',
            'max_active_users' => '4', 'max_branches' => '1', 'max_windows_devices' => '0',
            'max_lan_terminals' => '0', 'max_android_devices' => '0', 'max_ios_devices' => '0',
            'offline_verification_seconds' => '0', 'features' => 'inventory, pos',
            'revision' => '0', 'reason' => 'initial_configuration',
        ];
    }
}
