<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\Licensing\DesktopRecoveryAuthorityRehearsal;
use App\Services\Licensing\DesktopRefreshRecoveryContract;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use App\Support\Licensing\DesktopRecoveryStaging;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use Tests\Support\DesktopRecoveryFixture;
use Tests\TestCase;

final class DesktopRecoveryHttpRehearsalTest extends TestCase
{
    use DesktopRecoveryFixture;

    private const CSRF = 'recovery-http-test-session-token';

    private array $command;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.debug' => false,
            'database.connections.central' => ['driver' => 'sqlite', 'database' => ':memory:', 'foreign_key_constraints' => true],
        ]);
        DB::purge('central');
        $this->initialize(app('db'));
        $keys = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($keys)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($keys)),
        ]);
        $now = now()->toImmutable();
        $this->travelTo($now);
        $this->command = array_combine(
            ['old_lease', 'denial', 'replacement', 'device', 'review_digest'],
            $this->candidate(app('db'), $now),
        );

        // The booted application did not register any disabled fixture.
        self::assertNull(Route::getRoutes()->getByName(DesktopRecoveryStaging::ROUTE));

        config([
            'app.env' => 'staging',
            'pharmacy.platform_domain' => DesktopRecoveryStaging::HOST,
            'desktop_recovery_staging.enabled' => true,
            'desktop_recovery_staging.admin_id' => self::ADMIN,
            'desktop_recovery_staging.tenant_id' => self::TENANT,
            'desktop_recovery_staging.activation_id' => self::ACTIVATION,
            'desktop_recovery_staging.review_digest' => $this->command['review_digest'],
        ]);
        $this->app->instance('env', 'production');
        self::assertFalse(DesktopRecoveryStaging::enabled());
        $this->app->instance('env', 'staging');
        Route::middleware('web')->group(DesktopRecoveryStaging::register(...));
    }

    public function test_guest_and_tenant_session_cannot_use_the_platform_endpoint(): void
    {
        $this->submit(actor: null)->assertUnauthorized();
        $this->actingAs(new User, 'web');
        $this->submit(actor: null)->assertUnauthorized();
        $this->assertNoProofs();
    }

    public function test_a_session_token_and_fresh_platform_password_are_both_required(): void
    {
        $this->submit(csrf: false)->assertStatus(419);
        $this->withSession(['auth.password_confirmed_at' => now()->getTimestamp()]);
        $this->submit(['password' => null])->assertForbidden();
        $this->submit(['password' => 'incorrect'])->assertForbidden();
        $this->assertNoProofs();
    }

    public function test_active_platform_actor_must_have_the_exact_scoped_ability_and_review(): void
    {
        $other = '01J00000000000000000000007';
        DB::connection('central')->table('platform_admins')->insert([
            'id' => $other, 'email' => 'other-recovery-admin@example.test',
            'password' => Hash::make(self::PASSWORD), 'is_active' => true,
        ]);
        $this->submit(actor: $other)->assertForbidden();
        $this->submit(['review_digest' => str_repeat('0', 64)])->assertForbidden();
        DB::connection('central')->table('platform_admins')->where('id', self::ADMIN)->update(['is_active' => false]);
        $this->submit()->assertForbidden();
        $this->assertNoProofs();
    }

    public function test_malformed_envelopes_do_not_issue_proofs_or_echo_supplied_material(): void
    {
        $malformed = 'not-a-valid-signed-envelope';
        $replacement = $this->command['replacement'];
        $this->submit([
            'denial' => $malformed,
            'review_digest' => DesktopRecoveryAuthorityRehearsal::reviewDigest($this->command['old_lease'], $malformed, $replacement),
        ])->assertUnprocessable()->assertExactJson(['message' => 'Recovery was not issued.'])
            ->assertDontSee($malformed)->assertDontSee($replacement);
        $this->submit(['old_lease' => ['not-a-string']])->assertUnprocessable();
        $this->submit(['replacement' => str_repeat('x', 8193)])->assertUnprocessable();
        $this->assertNoProofs();
    }

    public function test_revoked_suspended_or_expired_scope_cannot_receive_a_proof(): void
    {
        $db = DB::connection('central');
        $db->table('license_activations')->where('id', self::ACTIVATION)->update(['revoked_at' => now()->toDateTimeString()]);
        $this->submit()->assertConflict()->assertExactJson(['message' => 'Recovery was not issued.']);
        $db->table('license_activations')->where('id', self::ACTIVATION)->update(['revoked_at' => null]);
        $db->table('subscriptions')->where('id', self::SUBSCRIPTION)->update(['status' => 'suspended']);
        $this->submit()->assertConflict();
        $db->table('subscriptions')->where('id', self::SUBSCRIPTION)->update(['status' => 'active', 'ends_at' => now()->toDateTimeString()]);
        $this->submit()->assertConflict();
        $this->assertNoProofs();
    }

    public function test_exact_http_retry_returns_same_proof_without_signing_and_rechecks_live_state(): void
    {
        $first = $this->submit()->assertOk()->assertHeaderContains('Cache-Control', 'no-store');
        $reply = $first->json();
        self::assertSame(['recovery_proof'], array_keys($reply));
        $claims = app(SignedTokenVerifier::class)->verify($reply['recovery_proof'], purpose: DesktopRefreshRecoveryContract::PURPOSE);
        self::assertSame(2, $claims['authority_revision']);

        $signer = $this->createMock(OfflineLeaseSigner::class);
        $signer->expects(self::never())->method('sign');
        $this->app->instance(OfflineLeaseSigner::class, $signer);
        $this->submit()->assertOk()->assertExactJson($reply);
        $this->submit(['password' => 'incorrect'])->assertForbidden();
        $db = DB::connection('central');
        $db->table('licenses')->where('id', self::LICENSE)->update(['status' => 'revoked']);
        $this->submit()->assertConflict()->assertDontSee($reply['recovery_proof']);
        $db->table('licenses')->where('id', self::LICENSE)->update(['status' => 'active']);
        $this->travelTo(now()->setTimestamp($claims['expires_at']));
        $this->submit()->assertConflict()->assertDontSee($reply['recovery_proof']);
        self::assertSame(1, $db->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
    }

    public function test_the_registered_route_still_requires_https_and_the_exact_isolated_stage(): void
    {
        $this->submit(url: 'http://'.DesktopRecoveryStaging::HOST.DesktopRecoveryStaging::PATH)->assertNotFound();
        $this->submit(url: 'https://platform.darmaltoon.com'.DesktopRecoveryStaging::PATH)->assertNotFound();

        $this->app->instance('env', 'production');
        $this->submit()->assertNotFound();
        $this->app->instance('env', 'staging');
        config(['desktop_recovery_staging.enabled' => false]);
        $this->submit()->assertNotFound();
        config(['desktop_recovery_staging.enabled' => true]);
        config(['database.connections.central.driver' => 'mysql']);
        $this->submit()->assertNotFound();
        $this->assertNoProofs();
    }

    public function test_credentials_and_envelopes_are_not_accepted_in_query_strings(): void
    {
        $url = 'https://'.DesktopRecoveryStaging::HOST.DesktopRecoveryStaging::PATH.'?unexpected=extra';
        $this->submit(url: $url)->assertUnprocessable();
        $this->submit(['excess' => str_repeat('x', 32769)])->assertStatus(413);
        $this->assertNoProofs();
    }

    public function test_failed_password_attempts_are_limited_per_platform_account(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->submit(['password' => 'incorrect'])->assertForbidden();
        }

        $this->submit()->assertTooManyRequests()->assertHeaderContains('Cache-Control', 'no-store');
        $this->assertNoProofs();
    }

    public function test_the_signed_denial_route_requires_its_own_switch_and_the_exact_isolated_environment(): void
    {
        self::assertNull(Route::getRoutes()->getByName(DesktopRecoveryStaging::DENIAL_ROUTE));
        self::assertFalse(DesktopRecoveryStaging::denialEnabled());
        $lease = $this->command['old_lease'];
        config([
            'desktop_recovery_staging.denial_enabled' => true,
            'desktop_recovery_staging.denial_lease_sha256' => hash('sha256', $lease),
        ]);
        Route::prefix('api')->group(DesktopRecoveryStaging::registerDenial(...));
        $path = 'https://'.DesktopRecoveryStaging::HOST.'/api'.DesktopRecoveryStaging::DENIAL_PATH;

        $this->postJson($path, ['device_id' => $this->command['device']])->assertUnauthorized();
        $this->postJson($path, ['device_id' => 'other-device'], ['Authorization' => 'Bearer '.$lease])->assertUnauthorized();
        $this->postJson($path, ['device_id' => $this->command['device']], ['Authorization' => 'Bearer '.$lease])->assertConflict();

        $this->app->instance('env', 'production');
        $this->postJson($path, ['device_id' => $this->command['device']], ['Authorization' => 'Bearer '.$lease])->assertNotFound();
        $this->app->instance('env', 'staging');
        config(['desktop_recovery_staging.denial_enabled' => false]);
        $this->postJson($path, ['device_id' => $this->command['device']], ['Authorization' => 'Bearer '.$lease])->assertNotFound();
    }

    private function submit(array $overrides = [], ?string $actor = self::ADMIN, bool $csrf = true, ?string $url = null): TestResponse
    {
        $guard = Auth::guard('platform');
        $sessionKey = $guard->getName();
        $guard->forgetUser();
        $this->withSession(['_token' => self::CSRF, $sessionKey => $actor]);

        return $this->postJson(
            $url ?? 'https://'.DesktopRecoveryStaging::HOST.DesktopRecoveryStaging::PATH,
            array_replace($this->command, ['password' => self::PASSWORD], $overrides),
            $csrf ? ['X-CSRF-TOKEN' => self::CSRF] : ['Sec-Fetch-Site' => 'same-origin'],
        );
    }

    private function assertNoProofs(): void
    {
        self::assertSame(0, DB::connection('central')->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
    }
}
