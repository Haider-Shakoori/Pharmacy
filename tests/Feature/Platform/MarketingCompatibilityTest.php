<?php

namespace Tests\Feature\Platform;

use App\Services\Marketing\GoogleSearchConsoleSyncService;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketingCompatibilityTest extends TestCase
{
    public function test_unconfigured_search_console_exposes_safe_status_without_network(): void
    {
        config([
            'pharmacy.gsc_credentials_path' => '',
            'pharmacy.gsc_site_url' => 'https://example.test/',
            'pharmacy.marketing_analytics_db_path' => '',
        ]);
        Http::fake();
        $sync = app(GoogleSearchConsoleSyncService::class);
        $status = $sync->status();

        $this->assertFalse($sync->configured());
        $this->assertFalse($status['configured']);
        $this->assertNull($status['last_success_at']);
        Http::assertNothingSent();
    }

    public function test_search_console_command_is_registered(): void
    {
        $this->assertArrayHasKey('marketing:gsc:sync', Artisan::all());
    }
}
