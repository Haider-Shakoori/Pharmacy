<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Branch;
use App\Models\JournalEntry;
use App\Models\SafeClosing;
use App\Models\SafeMovement;
use App\Models\StockLocation;
use App\Services\Safe\SafeService;
use App\Services\Access\RbacProvisioner;
use App\Services\Subscriptions\TrialProvisioner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SafeClosingTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_safe_is_created_for_the_default_stock_location(): void
    {
        $tenant = $this->createTenant(['slug' => 'safe-test']);

        $tenant->run(function (): void {
            $branch = Branch::query()->create([
                'code' => 'KBL',
                'name' => 'Kabul',
                'is_default' => true,
                'is_active' => true,
            ]);

            $location = StockLocation::query()->create([
                'branch_id' => $branch->id,
                'code' => 'MAIN',
                'name' => 'Main',
                'is_default' => true,
                'is_active' => true,
            ]);

            $safe = app(SafeService::class)->ensureDefaultSafe();

            $this->assertSame('MAIN-SAFE', $safe->code);
            $this->assertSame($location->id, $safe->stock_location_id);
            $this->assertTrue($safe->is_default);
            $this->assertSame('0.0000', app(SafeService::class)->balance($safe));
        });
    }

    public function test_safe_closing_displays_prerequisites_and_validation_without_duplicate_cash(): void
    {
        $this->withoutVite();
        $tenant = $this->createTenant(['slug' => 'safe-feedback']);
        app(TrialProvisioner::class)->provision($tenant);
        $owner = app(RbacProvisioner::class)->provisionOwner($tenant, 'Owner', 'owner@example.test', 'password123');

        [$safe, $location, $journalCount] = $tenant->run(function () use ($owner): array {
            $branch = Branch::query()->create(['code' => 'KBL', 'name' => 'Kabul', 'is_default' => true, 'is_active' => true]);
            $location = StockLocation::query()->create(['branch_id' => $branch->id, 'code' => 'MAIN', 'name' => 'Main', 'is_default' => true, 'is_active' => true]);
            $service = app(SafeService::class);
            $safe = $service->ensureDefaultSafe();
            // Fixture representing a previously recorded safe receipt, not a second transfer.
            SafeMovement::query()->create([
                'cash_safe_id' => $safe->id,
                'business_date' => $service->businessDate(),
                'direction' => 'in',
                'movement_type' => 'owner_deposit',
                'amount' => '7.0000',
                'reason' => 'Existing QA cash',
                'idempotency_key' => 'safe-feedback-fixture',
                'created_by' => $owner->id,
                'occurred_at' => now(),
            ]);

            return [$safe, $location, JournalEntry::query()->count()];
        });

        $this->onTenantDomain($tenant)->actingAs($owner);
        $url = '/safe?safe='.$safe->id;
        $close = '/safe/'.$safe->id.'/closing/finalize';
        $initial = $this->get($url)->assertOk()
            ->assertSee('data-prerequisite="daily_finalized" data-complete="false"', false)
            ->assertSee('Go to Daily Closing')
            ->assertSee('location='.$location->id);

        // Feature requests do not automatically retain Set-Cookie like a browser.
        // Carry the encrypted session cookie rather than relying on a shared in-memory store.
        $cookieName = config('session.cookie');
        $cookie = $initial->getCookie($cookieName, false);
        $this->assertNotNull($cookie);
        $this->withUnencryptedCookie($cookieName, $cookie->getValue());

        $rejected = $this->from($url)->post($close, ['counted_balance' => '7.00', 'notes' => 'QA counted cash'])
            ->assertRedirect(route('pharmacy.safe.index', ['safe' => $safe->id]))
            ->assertSessionHasErrors(['closing' => 'Finalize Daily Closing for this location before Safe Closing.'])
            ->assertSessionHasInput('counted_balance', '7.00')
            ->assertSessionHasInput('notes', 'QA counted cash');

        $redirectCookie = $rejected->getCookie($cookieName, false);
        $this->assertNotNull($redirectCookie);
        $this->withUnencryptedCookie($cookieName, $redirectCookie->getValue());
        $this->get($rejected->headers->get('Location'))->assertOk()
            ->assertSee('data-safe-validation-errors', false)
            ->assertSee('Finalize Daily Closing for this location before Safe Closing.')
            ->assertSee('value="7.00"', false)
            ->assertSee('value="QA counted cash"', false);

        // Flash feedback must expire after the redirected page has displayed it.
        $this->get($url)->assertOk()
            ->assertDontSee('data-safe-validation-errors', false)
            ->assertDontSee('value="QA counted cash"', false);

        $tenant->run(function () use ($safe, $journalCount): void {
            $this->assertSame(0, SafeClosing::query()->count());
            $this->assertSame(1, SafeMovement::query()->where('cash_safe_id', $safe->id)->count());
            $this->assertSame($journalCount, JournalEntry::query()->count());
        });

        $this->post('/daily-closing/finalize', ['stock_location_id' => $location->id, 'counted_cash' => 0])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->get($url)->assertOk()
            ->assertSee('data-prerequisite="daily_finalized" data-complete="true"', false);
        $this->post($close, ['counted_balance' => '7.00', 'notes' => 'QA counted cash'])
            ->assertRedirect()->assertSessionHasNoErrors();
        $this->post($close, ['counted_balance' => '7.00', 'notes' => 'Duplicate attempt'])
            ->assertRedirect()->assertSessionHasErrors('closing');

        $tenant->run(function () use ($safe, $journalCount): void {
            $closing = SafeClosing::query()->where('cash_safe_id', $safe->id)->sole();
            $this->assertSame('finalized', $closing->status);
            $this->assertSame('0.0000', $closing->variance);
            $this->assertSame('7.0000', $closing->counted_balance);
            $this->assertSame(1, SafeMovement::query()->where('cash_safe_id', $safe->id)->count());
            $this->assertSame($journalCount, JournalEntry::query()->count());
        });
    }
}
