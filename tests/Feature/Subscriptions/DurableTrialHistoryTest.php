<?php

namespace Tests\Feature\Subscriptions;

use App\Models\PlatformAdmin;
use App\Services\Subscriptions\DurableTrialHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class DurableTrialHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_reuse_requires_a_scoped_audited_exception(): void
    {
        config(['license_trial_review.enabled' => true]);
        $db = DB::connection('central');
        $history = app(DurableTrialHistory::class);
        $first = (string) Str::ulid();
        $second = (string) Str::ulid();
        $now = now()->getTimestamp();
        $fingerprint = str_repeat('a', 64);
        $allow = fn (string $tenant, int $time) => $db->transaction(fn () => $history->allowEvidence($db, $tenant, 'verified_device_reuse', $fingerprint, $time));
        $this->assertTrue($allow($first, $now));
        $this->assertFalse($allow($second, $now));
        $review = $db->table('license_trial_reviews')->where('tenant_id', $second)->first();
        $this->assertSame('pending', $review->status);

        $admin = PlatformAdmin::query()->create(['name' => 'Reviewer', 'email' => 'review@example.test', 'password' => 'password', 'is_active' => true]);
        $this->actingAs($admin, 'platform');
        $url = "/platform/license-security/trial-reviews/{$review->id}/decision";
        $data = ['decision' => 'approved', 'reason' => 'verified_device_transfer', 'confirm' => '1'];
        $this->post($url, $data)->assertForbidden();
        config(['license_trial_review.admin_ids' => [(string) $admin->id]]);
        $this->post($url, $data)->assertRedirect();
        $this->assertTrue($allow($second, $now));
        $this->assertTrue($allow($second, $now + 86401));
        $this->assertFalse($allow((string) Str::ulid(), $now));
        $this->assertDatabaseHas('license_trial_review_audits', ['review_id' => $review->id, 'action' => 'approved', 'actor_id' => $admin->id], 'central');
        $this->assertDatabaseHas('license_trial_review_audits', ['review_id' => $review->id, 'action' => 'consumed'], 'central');
    }
}
