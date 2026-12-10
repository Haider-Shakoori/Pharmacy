<?php

namespace Tests\Feature\Platform;

use App\Models\PlatformAdmin;
use App\Models\TrialRequest;
use App\Models\WebsiteLead;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class ProductionOnboardingCompatibilityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
        $admin = PlatformAdmin::query()->create([
            'name' => 'Platform Admin', 'email' => 'admin@example.test',
            'password' => 'password', 'is_active' => true,
        ]);
        $this->actingAs($admin, 'platform');
    }

    public function test_lead_conversion_creates_one_linked_trial_request(): void
    {
        $lead = $this->lead('owner@example.test');

        for ($i = 0; $i < 2; $i++) {
            $this->put('/platform/demo-requests/'.$lead->id, ['status' => 'trial', 'is_test' => false])
                ->assertRedirect()->assertSessionHasNoErrors();
        }

        $trial = TrialRequest::query()->where('website_lead_id', $lead->id)->sole();
        $this->assertSame('pending', $trial->status);
        $this->assertSame('owner@example.test', $trial->owner_email);
        $this->assertNull($trial->owner_password_ciphertext);
        $this->assertSame('trial', $lead->fresh()->status);
    }

    public function test_lead_without_email_is_not_converted(): void
    {
        $lead = $this->lead(null);
        $this->put('/platform/demo-requests/'.$lead->id, ['status' => 'trial', 'is_test' => false])
            ->assertRedirect()->assertSessionHasErrors('status');
        $this->assertSame('new', $lead->fresh()->status);
        $this->assertFalse(TrialRequest::query()->where('website_lead_id', $lead->id)->exists());
    }

    public function test_whatsapp_submission_is_logged_and_duplicate_is_blocked(): void
    {
        config([
            'relaywa-integration.invitation_enabled' => true,
            'relaywa-integration.url' => 'https://relaywa.example.test',
            'relaywa-integration.session_id' => 'disposable-session',
            'relaywa-integration.api_token' => 'disposable-test-token',
        ]);
        Http::fake(['https://relaywa.example.test/*' => Http::response(['accepted' => true], 200)]);
        $tenant = $this->createTenant(['phone_whatsapp' => '0701234567', 'locale' => 'fa']);
        $path = '/platform/tenants/'.$tenant->id.'/send-access-whatsapp';

        $this->post($path)->assertRedirect()->assertSessionHasNoErrors();
        $this->assertDatabaseHas('pharmacy_access_whatsapp_attempts', [
            'tenant_id' => $tenant->id, 'recipient' => '93701234567', 'locale' => 'fa', 'status' => 'submitted',
        ], 'central');
        Http::assertSent(fn ($request) => $request['to'] === '+93701234567'
            && str_contains($request['text'], '/set-password')
            && str_contains($request['text'], $tenant->business->owner_email));
        $this->post($path)->assertRedirect()->assertSessionHasErrors('whatsapp');
        Http::assertSentCount(1);
    }

    public function test_disabled_whatsapp_never_calls_external_service(): void
    {
        config(['relaywa-integration.invitation_enabled' => false]);
        Http::fake();
        $tenant = $this->createTenant();
        $this->post('/platform/tenants/'.$tenant->id.'/send-access-whatsapp')
            ->assertRedirect()->assertSessionHasErrors('whatsapp');
        Http::assertNothingSent();
    }

    private function lead(?string $email): WebsiteLead
    {
        return WebsiteLead::query()->create([
            'source' => 'fixture', 'source_id' => 1, 'kind' => 'demo',
            'language' => 'en', 'contact_name' => 'Example Owner', 'phone' => '0701234567',
            'email' => $email, 'pharmacy' => 'Example Pharmacy', 'status' => 'new',
            'is_test' => false, 'submitted_at' => now(),
        ]);
    }
}
