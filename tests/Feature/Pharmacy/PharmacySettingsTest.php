<?php

namespace Tests\Feature\Pharmacy;

use App\Models\User;
use App\Services\Access\RbacProvisioner;
use App\Services\DailyClosing\DailyClosingService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Settings\PharmacySettings;
use App\Services\Subscriptions\TrialProvisioner;
use App\Support\Tenancy\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class PharmacySettingsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
    }

    public function test_owner_can_update_tenant_local_profile_and_daily_closing_policy(): void
    {
        $tenant = $this->createTenant(['name' => 'Kabul Pharmacy', 'slug' => 'kabul']);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');

        $this->onTenantDomain($tenant)
            ->actingAs($owner)
            ->put('/settings', [
                'name' => 'Kabul City Pharmacy',
                'timezone' => 'Asia/Kabul',
                'locale' => 'fa',
                'phone' => '+93 700 000 000',
                'address' => 'Kabul',
                'receipt_footer' => 'Thank you',
                'business_day_rollover_time' => '02:30',
                'opening_cash_mode' => 'carry_forward',
                'require_counted_cash' => '1',
                'variance_note_threshold' => '100',
                'allow_reopen' => '1',
                'require_close_before_next_day' => '1',
                'block_online_sales_after_close' => '1',
                'warn_unsynced_devices_before_close' => '1',
                'low_stock_threshold' => '15',
                'near_expiry_days' => '60',
                'block_expired_sales' => '1',
                'fefo_enabled' => '1',
            ])
            ->assertRedirect();

        $profile = app(PharmacySettings::class)->profile($tenant);
        $closing = app(PharmacySettings::class)->dailyClosing($tenant);
        $inventory = app(PharmacySettings::class)->inventory($tenant);

        $this->assertSame('Kabul City Pharmacy', $profile['name']);
        $this->assertSame('fa', $profile['locale']);
        $this->assertSame('Kabul Pharmacy', $tenant->fresh()->business->pharmacy_name);
        $this->assertSame('02:30', $closing['business_day_rollover_time']);
        $this->assertEquals(100.0, $closing['variance_note_threshold']);
        $this->assertTrue($closing['require_counted_cash']);
        $this->assertTrue($closing['allow_reopen']);
        $this->assertSame(15, $inventory['low_stock_threshold']);
        $this->assertSame(60, $inventory['near_expiry_days']);
        $this->assertTrue($inventory['block_expired_sales']);
        $this->assertTrue($inventory['fefo_enabled']);
    }

    public function test_shift_switch_preserves_existing_behavior_and_rejects_open_shift_disable(): void
    {
        $tenant = $this->createTenant(['slug' => 'shift-policy']);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'shift-owner@example.test', 'password123');
        $location = app(InventoryProvisioner::class)->ensureDefaults($tenant);

        $tenant->run(function () use ($tenant, $owner, $location): void {
            $settings = app(PharmacySettings::class);
            $closing = app(DailyClosingService::class);
            $profile = $settings->profile($tenant);
            self::assertTrue($closing->shiftsEnabled());
            $shift = $closing->openShift($owner, $location, '0');
            try {
                $settings->persist($tenant, $profile, ['cashier_shifts_enabled' => false]);
                self::fail('Open shifts must prevent disabling shift management.');
            } catch (ValidationException $exception) {
                self::assertArrayHasKey('cashier_shifts_enabled', $exception->errors());
            }
            self::assertTrue($closing->shiftsEnabled());
            $closing->closeShift($shift, $owner, '0');
            $settings->persist($tenant, $profile, ['cashier_shifts_enabled' => false]);
            self::assertFalse($closing->shiftsEnabled());
            $settings->persist($tenant, $profile, ['variance_note_threshold' => 20]);
            self::assertFalse($closing->shiftsEnabled());
            self::assertFalse($closing->salesBlocked($location));

            foreach ([
                fn () => $closing->openShift($owner, $location, '0'),
                fn () => $closing->finalize($location, $owner, '0', null),
            ] as $operation) {
                try {
                    $operation();
                    self::fail('Disabled shift management must reject new closing operations.');
                } catch (ValidationException $exception) {
                    self::assertArrayHasKey('shift', $exception->errors());
                }
            }
            $settings->persist($tenant, $profile, ['cashier_shifts_enabled' => true]);
            self::assertTrue($closing->shiftsEnabled());
        });
    }

    public function test_cashier_cannot_open_settings(): void
    {
        $tenant = $this->createTenant(['name' => 'Kabul Pharmacy', 'slug' => 'kabul']);
        app(TrialProvisioner::class)->provision($tenant);
        $roles = app(RbacProvisioner::class)->ensureForTenant($tenant);

        $cashier = app(TenantContext::class)->run($tenant, function () use ($roles) {
            $user = User::query()->create([
                'name' => 'Cashier',
                'email' => 'cashier@example.test',
                'password' => 'password123',
            ]);
            $user->roles()->sync([$roles['cashier']->id]);

            return $user;
        });

        $this->onTenantDomain($tenant)
            ->actingAs($cashier)
            ->get('/settings')
            ->assertForbidden();
    }
}
