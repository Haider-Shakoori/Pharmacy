<?php

namespace Tests\Feature\Platform;

use App\Models\EntitlementConfigurationAudit;
use App\Models\PlatformAdmin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\Paginator;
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
