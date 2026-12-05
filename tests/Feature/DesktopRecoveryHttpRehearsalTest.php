<?php

namespace Tests\Feature;

use App\Models\PlatformAdmin;
use App\Models\User;
use App\Services\Licensing\DesktopRecoveryAuthorityRehearsal;
use App\Services\Licensing\DesktopRefreshRecoveryContract;
use App\Services\Licensing\OfflineLeaseSigner;
use App\Services\Licensing\SignedTokenVerifier;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;
use InvalidArgumentException;
use LogicException;
use Tests\Support\DesktopRecoveryFixture;
use Tests\TestCase;

final class DesktopRecoveryHttpRehearsalTest extends TestCase
{
    use DesktopRecoveryFixture;

    private const PATH = '/__test/desktop-recovery';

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

        // No application route exists. The rehearsal is mounted only into
        // this PHPUnit application's HTTP kernel, with disposable data.
        self::assertNull(Route::getRoutes()->getByName('rehearsal.desktop-recovery'));
        Gate::define(
            DesktopRecoveryAuthorityRehearsal::ABILITY,
            fn (PlatformAdmin $admin, array $scope, string $digest): bool => $admin->getKey() === self::ADMIN
                && $scope === ['tenant_id' => self::TENANT, 'subscription_id' => self::SUBSCRIPTION, 'license_id' => self::LICENSE, 'activation_id' => self::ACTIVATION]
                && hash_equals($this->command['review_digest'], $digest),
        );
        Route::post(self::PATH, function (Request $request, DesktopRecoveryAuthorityRehearsal $authority): JsonResponse {
            $platform = Auth::guard('platform');
            $actor = $platform->user();
            $fail = static fn (int $status): JsonResponse => response()->json(['message' => 'Recovery was not issued.'], $status, [
                'Cache-Control' => 'no-store, private',
            ]);
            if (! $actor instanceof PlatformAdmin) {
                return $fail(401);
            }
            // A fresh password check for this Platform actor on each attempt.
            // Tenant password confirmation (or a remembered login) cannot count.
            $password = $request->input('password');
            if (! $actor->is_active || $platform->viaRemember() || ! is_string($password)
                || strlen($password) > 255 || ! Hash::check($password, $actor->getAuthPassword())) {
                return $fail(403);
            }
            foreach (['old_lease' => 8192, 'denial' => 8192, 'replacement' => 8192, 'device' => 128, 'review_digest' => 64] as $field => $limit) {
                $value = $request->input($field);
                if (! is_string($value) || $value === '' || strlen($value) > $limit) {
                    return $fail(422);
                }
            }
            if (! preg_match('/\A[a-f0-9]{64}\z/', $request->input('review_digest'))) {
                return $fail(422);
            }

            try {
                $proof = $authority->record(
                    $request->input('old_lease'),
                    $request->input('denial'),
                    $request->input('replacement'),
                    $request->input('device'),
                    $request->input('review_digest'),
                );
            } catch (AuthorizationException) {
                return $fail(403);
            } catch (AuthenticationException|InvalidArgumentException) {
                return $fail(422);
            } catch (LogicException) {
                return $fail(409);
            }

            return response()->json(['recovery_proof' => $proof], 200, ['Cache-Control' => 'no-store, private']);
        })->middleware(['web', RequireRecoveryFixtureCsrf::class])->name('rehearsal.desktop-recovery');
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

        $this->app->instance(OfflineLeaseSigner::class, new class extends OfflineLeaseSigner
        {
            public function sign(array $payload): string
            {
                throw new LogicException('An exact retry must not sign another recovery.');
            }
        });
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

    private function submit(array $overrides = [], ?string $actor = self::ADMIN, bool $csrf = true): TestResponse
    {
        $guard = Auth::guard('platform');
        $sessionKey = $guard->getName();
        $guard->forgetUser();
        $this->withSession(['_token' => self::CSRF, $sessionKey => $actor]);

        return $this->postJson(
            'https://'.config('pharmacy.platform_domain').self::PATH,
            array_replace($this->command, ['password' => self::PASSWORD], $overrides),
            $csrf ? ['X-CSRF-TOKEN' => self::CSRF] : [],
        );
    }

    private function assertNoProofs(): void
    {
        self::assertSame(0, DB::connection('central')->table(DesktopRecoveryAuthorityRehearsal::TABLE)->count());
    }
}

/** The fixture exercises the framework token check instead of its PHPUnit bypass. */
final class RequireRecoveryFixtureCsrf extends PreventRequestForgery
{
    protected function runningUnitTests(): bool
    {
        return false;
    }

    protected function hasValidOrigin($request): bool
    {
        return false;
    }
}
