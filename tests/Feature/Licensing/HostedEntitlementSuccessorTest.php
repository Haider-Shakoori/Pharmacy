<?php

namespace Tests\Feature\Licensing;

use App\Http\Controllers\Pharmacy\EditionTransitionConsentController;
use App\Models\Branch;
use App\Models\CommercialPaymentReceipt;
use App\Models\LicenseActivation;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Role;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Models\User;
use App\Services\Branches\BranchProvisioningService;
use App\Services\Inventory\InventoryProvisioner;
use App\Services\Licensing\LicenseKeyService;
use App\Services\Licensing\LicenseLeaseObservations;
use App\Services\Licensing\ReleasedSubscriptionSupport;
use App\Services\Licensing\SignedTokenVerifier;
use App\Services\Subscriptions\EditionTransitionEvidence;
use App\Services\Subscriptions\EditionTransitionReview;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedCentralRolloutReservation;
use App\Services\Subscriptions\HostedCentralWriteHoldRehearsal;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedEntitlementSuccessorPublisher;
use App\Services\Subscriptions\HostedEntitlementSuccessors;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use App\Services\Subscriptions\HostedRolloutApproval;
use App\Services\Subscriptions\HostedRolloutApprovalLedger;
use App\Services\Subscriptions\HostedRolloutPhase;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\HostedRolloutStoreObservation;
use App\Services\Subscriptions\HostedTenantFenceReservation;
use App\Services\Subscriptions\HostedTenantShadowInstaller;
use App\Services\Subscriptions\HostedTenantWriteHoldRehearsal;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use App\Services\Subscriptions\ReleasedQuotaUsage;
use App\Services\Subscriptions\TenantQuotaCapacityExceeded;
use Carbon\Carbon;
use DateTimeImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use Tests\TestCase;

final class HostedEntitlementSuccessorTest extends TestCase
{
    public function test_only_exact_authorized_successors_replace_previous_entitlement_and_tenant_drift_closes_authority(): void
    {
        self::assertTrue(app()->environment('testing'));
        config([
            'database.connections.central.driver' => 'sqlite',
            'database.connections.central.database' => ':memory:',
            'database.connections.central.url' => null,
        ]);
        DB::purge('central');
        $central = DB::connection('central');
        self::assertSame(':memory:', $central->getDatabaseName());
        $this->artisan('migrate:fresh', ['--database' => 'central', '--force' => true])->assertExitCode(0);

        self::assertFalse(config('license_security.lease_observations_enabled'));
        $tenant = $this->createTenant(['slug' => 'successor-fixture']);
        $admin = PlatformAdmin::query()->create([
            'name' => 'Approver', 'email' => 'approver@fixture.test', 'password' => 'fixture-password', 'is_active' => true,
        ]);
        $this->actingAs($admin, 'platform');
        $plan = Plan::query()->create([
            'name' => 'Fixture plan', 'code' => 'SUCCESSOR-FIXTURE', 'price' => 1000, 'billing_period' => 'monthly',
            'max_android_devices' => 1, 'max_windows_devices' => 1, 'max_branches' => 1,
            'offline_grace_days' => 7, 'features' => [], 'is_active' => true, 'sort_order' => 1,
        ]);
        $subscription = Subscription::query()->create([
            'business_id' => $tenant->business->id, 'plan_id' => $plan->id, 'status' => 'active',
            'starts_at' => now()->subDay(), 'ends_at' => now()->addMonth(), 'auto_renew' => false,
        ]);
        $policy = EntitlementPolicy::fromArray([
            'schema_version' => 1, 'entitlement_version' => 1, 'edition' => 'all_in_one',
            'web' => true, 'desktop' => true, 'mobile' => true, 'desktop_cloud_sync' => true,
            'max_active_users' => 2, 'max_branches' => 1, 'max_windows_devices' => 1,
            'max_lan_terminals' => 0, 'max_android_devices' => 1, 'max_ios_devices' => 1,
            'offline_verification_seconds' => 3600, 'features' => [],
        ]);
        $key = app(LicenseKeyService::class)->rotate($subscription);
        $initial = $this->release($tenant, $subscription, $policy);
        $signing = sodium_crypto_sign_keypair();
        config([
            'pharmacy.license.signing_private_key' => base64_encode(sodium_crypto_sign_secretkey($signing)),
            'pharmacy.license.signing_public_key' => base64_encode(sodium_crypto_sign_publickey($signing)),
            'license_standalone_activation.enabled' => true,
            'license_security.lease_observations_enabled' => true,
            'license_standalone_activation.connected_windows_enabled' => true,
            'license_standalone_activation.connected_windows_grants_enabled' => true,
        ]);
        $device = sodium_crypto_sign_keypair();
        $request = [
            'license_key' => $key, 'mode' => 'connected', 'device_id' => (string) Str::uuid(),
            'key_algorithm' => 'ed25519', 'public_key' => base64_encode(sodium_crypto_sign_publickey($device)),
        ];
        $signChallenge = fn (array $challenge): array => [
            'challenge_token' => $challenge['challenge_token'],
            'signature' => base64_encode(sodium_crypto_sign_detached($challenge['signing_payload'], sodium_crypto_sign_secretkey($device))),
        ];
        $challenge = $this->postJson('/api/v2/desktop/activation/challenge', $request)->assertOk()->json('data');
        $first = $this->postJson('/api/v2/desktop/activation/complete', [...$request, ...$signChallenge($challenge)])
            ->assertOk()->json('data');
        $firstObservation = $central->table(LicenseLeaseObservations::TABLE)->sole();
        self::assertSame($first['activation_id'], $firstObservation->activation_id);
        self::assertSame(1, (int) $firstObservation->entitlement_version);
        self::assertSame($first['expires_at'], (int) $firstObservation->expires_at_epoch);
        self::assertNull($firstObservation->last_verified_at_epoch);
        // A hosted customer decision is independent from platform approval.
        self::assertFalse(config('edition_transition_evidence.customer_consent_enabled'));
        config(['edition_transition_evidence.customer_consent_enabled' => true]);
        $webOnly = EntitlementPolicy::fromArray(array_replace($policy->toArray(), [
            'entitlement_version' => 2, 'edition' => 'web_only',
            'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false,
            'max_windows_devices' => 0, 'max_lan_terminals' => 0, 'max_android_devices' => 0,
            'max_ios_devices' => 0, 'offline_verification_seconds' => 0,
        ]));
        $central->table('subscriptions')->where('id', $subscription->id)->update([
            'entitlement_snapshot' => json_encode($webOnly->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $tenant->run(function () use ($tenant, $central, $subscription, $webOnly, $admin): void {
            $owner = User::query()->firstOrCreate(['email' => $tenant->business->owner_email],
                ['name' => 'Fixture Owner', 'password' => 'fixture-owner-password', 'is_active' => true]);
            $owner->password = 'fixture-owner-password';
            $owner->save();
            $role = Role::query()->firstOrCreate(['code' => 'owner'], ['name' => 'Owner', 'is_system' => true]);
            $owner->roles()->syncWithoutDetaching([$role->id]);
            $controller = app(EditionTransitionConsentController::class);
            $manifest = str_repeat('e', 64);
            $request = static function (string $method, array $data) use ($owner): Request {
                $request = Request::create('/subscription/edition-transition', $method, $data, [], [], ['HTTP_ACCEPT' => 'application/json']);
                $request->setUserResolver(static fn () => $owner);

                return $request;
            };
            $review = $controller->review($request('GET', ['source_manifest_digest' => $manifest]))->getData(true);
            self::assertSame('missing', $review['decision_status']);
            $decision = [
                'source_manifest_digest' => $manifest, 'scope_digest' => $review['scope_digest'],
                'decision' => 'consent', 'password' => 'fixture-owner-password',
            ];
            $consented = $controller->decide($request('POST', $decision))->getData(true);
            self::assertSame('consented', $consented['decision_status']);
            self::assertFalse($consented['transfer_authorized']);
            config(['edition_transition_evidence.enabled' => true, 'edition_transition_evidence.admin_ids' => [(string) $admin->id]]);
            $reviewEvidence = fn (): array => app(HostedReleasedPolicyAuthority::class)->withReleased($tenant->id, $subscription->id,
                function (EntitlementPolicy $active, $lockedCentral) use ($tenant, $subscription, $webOnly, $manifest): array {
                    $local = DB::connection('tenant');
                    $prior = app(ReleasedPolicyExecutionScope::class)->currentPublication($lockedCentral, $local, $tenant->id, $subscription->id);

                    return app(EditionTransitionReview::class)->inspectLocked($prior, $webOnly, $lockedCentral, $local, $manifest);
                });
            $evidence = $reviewEvidence();
            self::assertSame('consented', $evidence['customer_decision']);
            self::assertFalse($evidence['all_gates_independently_verified']);
            self::assertFalse($evidence['publication_authorized']);
            self::assertSame('missing', $controller->review($request('GET', [
                'source_manifest_digest' => str_repeat('f', 64),
            ]))->getData(true)['decision_status']);
            $withdrawn = $controller->decide($request('POST', [...$decision, 'decision' => 'withdraw']))->getData(true);
            self::assertSame('withdrawn', $withdrawn['decision_status']);
            self::assertSame('withdrawn', $reviewEvidence()['customer_decision']);
            config(['edition_transition_evidence.enabled' => false]);
            self::assertSame(2, $central->table(EditionTransitionConsentController::TABLE)->count());
        });
        self::assertFalse(tenancy()->initialized);

        $newPolicy = EntitlementPolicy::fromArray(array_replace($policy->toArray(), [
            'entitlement_version' => 2, 'max_windows_devices' => 3, 'max_branches' => 2,
        ]));
        $id = (string) Str::ulid();
        $next = HostedEntitlementPublication::request($id, $tenant->id, $subscription->id, 1, $newPolicy,
            HostedEntitlementPublication::reviewDigest($id, $tenant->id, $subscription->id, 1, $newPolicy));
        $planDigest = (new HostedRolloutPlanner($next, $initial->digest))->digest();
        $central->table('subscriptions')->where('id', $subscription->id)->update([
            'entitlement_snapshot' => json_encode($newPolicy->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $read = fn (): array => $tenant->run(fn (): array => app(HostedReleasedPolicyAuthority::class)
            ->withReleased($tenant->id, $subscription->id, fn (EntitlementPolicy $active): array => $active->toArray()));
        $publish = function (string $digest) use ($tenant, $next): int {
            self::assertFalse(tenancy()->initialized);

            try {
                return $tenant->run(fn (): int => app(HostedEntitlementSuccessorPublisher::class)->publish($next, $digest));
            } finally {
                // A rejected publication can throw before Tenant::run restores
                // the central context. The test fixture owns that context.
                if (tenancy()->initialized) {
                    tenancy()->end();
                }
            }
        };

        self::assertSame(1, $read()['entitlement_version']);

        try {
            $publish($planDigest);
            self::fail('The successor publisher must be disabled by default.');
        } catch (AuthorizationException) {
            self::assertSame(0, $central->table(HostedEntitlementSuccessors::CENTRAL)->count());
        }

        config(['entitlement_successors.enabled' => true, 'entitlement_successors.admin_ids' => [(string) $admin->id]]);

        try {
            $publish(str_repeat('0', 64));
            self::fail('A mismatched reviewed plan must not release.');
        } catch (InvalidArgumentException) {
            self::assertSame(1, $read()['entitlement_version']);
        }

        $this->getJson(route('platform.entitlements.customers.review-successor', $tenant))->assertOk()
            ->assertJsonPath('publishable', true)
            ->assertJsonPath('impact.resources.max_windows_devices.observed', 1)
            ->assertJsonPath('impact.resources.max_windows_devices.proposed', 3)
            ->assertJsonPath('impact.resources.max_lan_terminals.observed', null);
        self::assertFalse(tenancy()->initialized);

        self::assertFalse(config('edition_transition_evidence.enabled'));
        config(['edition_transition_evidence.enabled' => true, 'edition_transition_evidence.admin_ids' => [(string) $admin->id]]);
        $tenant->run(fn () => app(HostedReleasedPolicyAuthority::class)->withReleased($tenant->id, $subscription->id,
            function (EntitlementPolicy $active, $lockedCentral) use ($tenant, $subscription, $newPolicy): void {
                $local = DB::connection('tenant');
                $prior = app(ReleasedPolicyExecutionScope::class)->currentPublication($lockedCentral, $local, $tenant->id, $subscription->id);
                self::assertNotNull($prior);
                $ledger = app(EditionTransitionEvidence::class);
                $manifest = str_repeat('a', 64);
                $otherManifest = str_repeat('b', 64);
                $ledger->recordLocked($prior, $newPolicy, $lockedCentral, $local, $manifest,
                    'source_backup_verified', str_repeat('c', 64), (string) Str::ulid(), true);
                $review = $ledger->reviewLocked($prior, $newPolicy, $lockedCentral, $local, $manifest);
                self::assertSame('attested', $review['source_backup_verified']);
                self::assertSame('missing', $review['customer_consent']);
                self::assertSame('missing', $ledger->reviewLocked($prior, $newPolicy, $lockedCentral, $local, $otherManifest)['source_backup_verified']);
                $ledger->recordLocked($prior, $newPolicy, $lockedCentral, $local, $manifest,
                    'source_backup_verified', str_repeat('d', 64), (string) Str::ulid(), false);
                self::assertSame('failed', $ledger->reviewLocked($prior, $newPolicy, $lockedCentral, $local, $manifest)['source_backup_verified']);
                self::assertSame(2, $lockedCentral->table(EditionTransitionEvidence::TABLE)->count());
            }));
        self::assertFalse(tenancy()->initialized);

        $released = $publish($planDigest);
        self::assertSame($released, $publish($planDigest));
        self::assertSame(2, $read()['entitlement_version']);
        self::assertSame(3, $read()['max_windows_devices']);
        self::assertSame(2, $read()['max_branches']);
        self::assertSame(1, $central->table(HostedEntitlementSuccessors::CENTRAL)->count());

        // Direct provisioning must acquire the released successor's transaction
        // pair instead of pre-opening a legacy central transaction.
        $main = app(InventoryProvisioner::class)->ensureDefaults($tenant);
        $tenant->run(function () use ($main): void {
            $service = app(BranchProvisioningService::class);
            $branch = $service->create(['code' => 'NORTH', 'name' => 'North']);
            self::assertSame('MAIN', $branch->locations()->sole()->code);
            self::assertNotSame($main->id, $branch->locations()->sole()->id);
            try {
                $service->create(['code' => 'SOUTH', 'name' => 'South']);
                self::fail('The released successor must enforce the two-branch limit.');
            } catch (TenantQuotaCapacityExceeded $exception) {
                self::assertSame(2, $exception->limit);
            }
            self::assertSame(2, Branch::query()->where('is_active', true)->count());
        });
        self::assertFalse(tenancy()->initialized);

        $cached = ['entitlement_token' => $first['entitlement_token'], 'device_id' => $request['device_id']];
        $this->postJson('/api/v2/desktop/session/challenge', [...$cached, 'email' => 'owner@fixture.test'])->assertUnauthorized();
        $refresh = $this->postJson('/api/v2/desktop/activation/refresh/challenge', $cached)->assertOk()->json('data');
        $renewed = $this->postJson('/api/v2/desktop/activation/refresh/complete', [...$cached, ...$signChallenge($refresh)])
            ->assertOk()->json('data');
        $claims = app(SignedTokenVerifier::class)->verify($renewed['entitlement_token'], purpose: 'license_entitlements');
        self::assertSame(2, $claims['entitlement_version']);
        self::assertSame($first['activation_id'], $claims['activation_id']);
        self::assertSame(3, $claims['policy']['max_windows_devices']);
        $observations = $central->table(LicenseLeaseObservations::TABLE)->where('subscription_id', $subscription->id);
        self::assertSame(2, (clone $observations)->count());
        self::assertNull((clone $observations)->where('entitlement_version', 1)->value('last_verified_at_epoch'));
        $currentLease = ['entitlement_token' => $renewed['entitlement_token'], 'device_id' => $request['device_id'], 'email' => 'owner@fixture.test'];
        $this->postJson('/api/v2/desktop/session/challenge', $currentLease)->assertOk();
        $this->postJson('/api/v2/desktop/session/challenge', $currentLease)->assertOk();
        self::assertSame(2, (clone $observations)->count());
        self::assertNotNull((clone $observations)->where('entitlement_version', 2)->value('last_verified_at_epoch'));
        self::assertNull((clone $observations)->where('entitlement_version', 1)->value('last_verified_at_epoch'));
        self::assertFalse(tenancy()->initialized);
        $usage = app(ReleasedQuotaUsage::class)->read($tenant, $subscription);
        self::assertNotNull($usage);
        self::assertSame(2, $usage['revision']);
        self::assertSame(['used' => 1, 'limit' => 3, 'remaining' => 2, 'over_by' => 0], $usage['resources']['max_windows_devices']);
        self::assertNull($usage['resources']['max_lan_terminals']['used']);
        self::assertNull($usage['resources']['max_lan_terminals']['remaining']);
        self::assertFalse(tenancy()->initialized);

        $this->withoutVite();
        config([
            'entitlement_admin.enabled' => true,
            'license_security.read_enabled' => true,
            'license_security.read_admin_ids' => [(string) $admin->id],
        ]);
        $url = route('platform.license-security.index', ['subscription_id' => $subscription->id]);
        // Synthetic unrelated scope must never leak into the selected customer view.
        $central->table(LicenseLeaseObservations::TABLE)->insert([
            ...(array) $firstObservation,
            'id' => str_repeat('a', 64), 'tenant_id' => (string) Str::ulid(),
            'subscription_id' => (string) Str::ulid(), 'entitlement_version' => 99,
        ]);
        $this->actingAs($admin, 'platform')->get($url)->assertOk()
            ->assertViewHas('leaseObservations', static fn (array $rows): bool => count($rows) === 2
                && collect($rows)->firstWhere('revision', 2)['verified'] !== null
                && collect($rows)->firstWhere('revision', 1)['verified'] === null
                && array_keys($rows[0]) === ['platform', 'revision', 'issued', 'expires', 'verified'])
            ->assertSee('data-lease-observations', false)
            ->assertDontSee($renewed['entitlement_token'])
            ->assertViewHas('releasedUsage', $usage)
            ->assertSee('data-released-quota-usage', false)
            ->assertSee(__('released_quota.revision', ['revision' => 2]));
        self::assertFalse(tenancy()->initialized);

        // The same released-policy authority also protects lifecycle actions.
        // Earlier platform review requests share the authenticated throttle bucket.
        // Start a fresh window without disabling production throttling.
        $this->travel(61)->seconds();
        $lifecycle = route('platform.license-security.lifecycle', $subscription);
        $activation = LicenseActivation::query()->findOrFail($first['activation_id']);
        $originalVersion = $activation->session_version;
        $originalExpiry = $subscription->fresh()->ends_at->getTimestamp();
        $payload = [
            'action' => 'suspend', 'reason' => 'security_incident', 'confirm' => true,
            'request_id' => (string) Str::ulid(), 'expected_status' => 'active',
            'expected_expiry' => $originalExpiry, 'expected_revision' => 2,
            'expected_license_version' => $subscription->license->version,
            'expected_lifecycle_revision' => 0,
        ];
        $this->postJson($lifecycle, $payload)->assertNotFound();
        config(['license_security.write_enabled' => true]);
        $this->postJson($lifecycle, $payload)->assertForbidden();
        config(['license_security.write_admin_ids' => [(string) $admin->id]]);
        $this->get($url)->assertOk()->assertViewHas('management', static fn (array $state): bool => $state['can_suspend'] && $state['can_renew'])
            ->assertSee('data-license-management', false);
        $this->postJson($lifecycle, [...$payload, 'confirm' => false])->assertUnprocessable();
        $this->postJson($lifecycle, [...$payload, 'expected_revision' => 1])->assertUnprocessable();
        self::assertSame('active', $subscription->fresh()->status->value);

        $this->postJson($lifecycle, $payload)->assertOk();
        $this->postJson($lifecycle, $payload)->assertOk();
        self::assertSame('suspended', $subscription->fresh()->status->value);
        self::assertSame($originalExpiry, $subscription->fresh()->ends_at->getTimestamp());
        self::assertSame($originalVersion + 1, $activation->fresh()->session_version);
        self::assertNull($activation->fresh()->revoked_at);
        $this->postJson('/api/v2/desktop/session/challenge', $currentLease)->assertUnauthorized();

        $reactivate = [...$payload, 'action' => 'reactivate', 'reason' => 'customer_request',
            'request_id' => (string) Str::ulid(), 'expected_status' => 'suspended', 'expected_lifecycle_revision' => 1];
        $this->postJson($lifecycle, $reactivate)->assertOk();
        self::assertSame('active', $subscription->fresh()->status->value);
        $this->postJson($lifecycle, [...$payload, 'request_id' => (string) Str::ulid()])->assertUnprocessable();

        $renew = [...$payload, 'action' => 'renew', 'reason' => 'contract_change',
            'request_id' => (string) Str::ulid(), 'expected_lifecycle_revision' => 2, 'expected_term_months' => 1];
        $this->postJson($lifecycle, $renew)->assertOk();
        $this->postJson($lifecycle, $renew)->assertOk();
        self::assertSame(Carbon::createFromTimestamp($originalExpiry)->addMonthNoOverflow()->getTimestamp(), $subscription->fresh()->ends_at->getTimestamp());
        $this->travelBack();

        self::assertSame(3, ReleasedSubscriptionSupport::revision($subscription->license->id));
        self::assertSame(0, CommercialPaymentReceipt::query()->count());
        self::assertSame(1, $subscription->license->activations()->count());
        self::assertFalse(tenancy()->initialized);

        $tenant->run(fn () => DB::connection('tenant')->table(HostedEntitlementSuccessors::TENANT)
            ->where('publication_id', $id)->update(['plan_digest' => str_repeat('f', 64)]));
        self::assertNull(app(ReleasedQuotaUsage::class)->read($tenant, $subscription));
        self::assertFalse(tenancy()->initialized);
        $this->get($url)->assertOk()->assertViewHas('releasedUsage', static fn ($value): bool => $value === null)
            ->assertSee(__('released_quota.unverified'));
        self::assertFalse(tenancy()->initialized);
        $this->expectException(LogicException::class);
        $read();
    }

    private function release(Tenant $tenant, Subscription $subscription, EntitlementPolicy $policy): HostedEntitlementPublication
    {
        $id = (string) Str::ulid();
        $reference = (string) Str::ulid();
        $digest = HostedEntitlementPublication::reviewDigest($id, $tenant->id, $subscription->id, 0, $policy);
        $publication = HostedEntitlementPublication::request($id, $tenant->id, $subscription->id, 0, $policy, $digest);
        $central = DB::connection('central');
        $central->table('subscriptions')->where('id', $subscription->id)->update(['entitlement_snapshot' => json_encode($policy->toArray(), JSON_THROW_ON_ERROR)]);
        $central->table('hosted_entitlement_publication_candidates')->insert([
            'id' => $id, 'tenant_id' => $tenant->id, 'subscription_id' => $subscription->id,
            'prior_active_revision' => 0, 'revision' => 1, 'review_digest' => $digest,
            'approval_reference_id' => $reference, 'state' => 'requested',
            'pending_policy' => json_encode($policy->toArray(), JSON_THROW_ON_ERROR),
        ]);
        $now = new DateTimeImmutable('@'.now()->getTimestamp());
        $approval = new HostedRolloutApproval((new HostedRolloutPlanner($publication, null))->digest(), $reference, $now, $now->modify('+1 hour'));
        $ledger = app(HostedRolloutApprovalLedger::class);
        $ledger->recordInitial($publication, $approval, (string) Str::ulid(), $now);
        $tenant->run(function () use ($publication, $approval, $now): void {
            app(HostedTenantShadowInstaller::class)->installInitial($publication, $approval, $now);
            $shadow = new HostedRolloutStoreObservation(HostedRolloutPhase::ShadowInstalled, 0, 0, null, $publication->digest, hash('sha256', $publication->tenantQuotaCandidate()));
            $reservation = app(HostedCentralRolloutReservation::class)->holdInitial($publication, $approval, $shadow, $now);
            $centralHold = app(HostedCentralWriteHoldRehearsal::class);
            $centralHold->hold($publication, $reservation, $now);
            $evidence = new HostedRolloutStoreObservation(HostedRolloutPhase::Held, $reservation->epoch, 0, null, $reservation->publicationDigest);
            $fence = app(HostedTenantFenceReservation::class)->reserveInitial($publication, $evidence, $shadow, $approval, $now, true);
            $tenantHold = app(HostedTenantWriteHoldRehearsal::class);
            $tenantHold->hold($fence, $now);
            $tenantHold->promoteInitial($centralHold, $publication, $now);
            $tenantHold->confirmInitial($centralHold, $publication, $now);
            $tenantHold->releaseTenantInitial($centralHold, $publication, $now);
            $tenantHold->releaseCentralInitial($centralHold, $publication, $now);
        });

        return $publication;
    }
}
