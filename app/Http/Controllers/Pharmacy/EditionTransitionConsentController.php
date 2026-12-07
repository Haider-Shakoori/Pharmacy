<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\Subscriptions\EditionTransitionEvidence;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use LogicException;

final class EditionTransitionConsentController extends Controller
{
    public const TABLE = 'edition_transition_customer_decisions';

    public function review(Request $request): JsonResponse|Response
    {
        return $this->respond($request, false);
    }

    public function decide(Request $request): JsonResponse|Response
    {
        return $this->respond($request, true);
    }

    private function respond(Request $request, bool $write): JsonResponse|Response
    {
        abort_unless(config('edition_transition_evidence.customer_consent_enabled') === true, 404);
        $actor = $request->user('web');
        abort_unless($actor instanceof User && $actor->is_active && tenancy()->initialized, 403);
        $tenantId = (string) tenancy()->tenant->getTenantKey();
        if (! $write && ! $request->filled('source_manifest_digest') && ! $request->expectsJson() && $request->acceptsHtml()) {
            // Authenticate the active business owner before showing even the input form.
            $business = DB::connection('central')->table('businesses')->where('tenant_id', $tenantId)->first();
            abort_unless($business !== null && is_string($business->owner_email) && $business->owner_email !== ''
                && Str::lower((string) $actor->email) === Str::lower($business->owner_email)
                && $actor->roles()->where('code', 'owner')->where('is_system', true)->exists(), 403);

            return response()->view('pharmacy.subscription.edition-transition', ['review' => null])->header('Cache-Control', 'private, no-store');
        }
        $input = $request->validate([
            'source_manifest_digest' => ['required', 'regex:/\\A[0-9a-f]{64}\\z/'],
            ...($write ? [
                'scope_digest' => ['required', 'regex:/\\A[0-9a-f]{64}\\z/'],
                'decision' => ['required', 'in:consent,withdraw'],
                'password' => ['required', 'string', 'max:200'],
            ] : []),
        ]);
        $central = DB::connection('central');
        $subscription = $central->table('subscriptions as s')->join('businesses as b', 'b.id', '=', 's.business_id')
            ->where('b.tenant_id', $tenantId)->sole(['s.id']);
        try {
            $result = app(HostedReleasedPolicyAuthority::class)->withReleased($tenantId, (string) $subscription->id,
                function (EntitlementPolicy $current, Connection $central) use ($tenantId, $subscription, $actor, $input, $write): array {
                    $local = DB::connection('tenant');
                    $prior = app(ReleasedPolicyExecutionScope::class)->currentPublication($central, $local, $tenantId, (string) $subscription->id);
                    $business = $central->table('businesses')->where('tenant_id', $tenantId)->lockForUpdate()->first();
                    $owner = (new User)->setConnection('tenant')->newQuery()->whereKey($actor->getKey())->lockForUpdate()->first();
                    abort_unless($prior !== null && $business !== null && $owner !== null && $owner->is_active
                        && is_string($business->owner_email) && $business->owner_email !== ''
                        && Str::lower((string) $owner->email) === Str::lower($business->owner_email)
                        && $owner->roles()->where('code', 'owner')->where('is_system', true)->exists(), 403);

                    $stored = $central->table('subscriptions')->where('id', $subscription->id)->lockForUpdate()->value('entitlement_snapshot');
                    $proposed = app(EntitlementResolver::class)->resolveSubscription($stored);
                    if ($proposed === null || $proposed->toArray()['entitlement_version'] !== $prior->revision + 1
                        || ! $current->toArray()['web']) {
                        throw new LogicException('No hosted owner transition review is available.');
                    }
                    $before = $current->toArray();
                    $after = $proposed->toArray();
                    $topologyChanged = false;
                    foreach (['edition', 'web', 'desktop', 'mobile', 'desktop_cloud_sync'] as $field) {
                        $topologyChanged = $topologyChanged || $before[$field] !== $after[$field];
                    }
                    if (! $topologyChanged) {
                        throw new LogicException('No edition transition is staged.');
                    }
                    $digest = EditionTransitionEvidence::digest($prior, $proposed, $input['source_manifest_digest']);
                    $now = time();
                    if ($write) {
                        abort_unless(hash_equals($digest, $input['scope_digest']), 409);
                        abort_unless(Hash::check($input['password'], $owner->password), 403);
                        $central->table(self::TABLE)->insert([
                            'id' => (string) Str::ulid(),
                            'tenant_id' => $tenantId,
                            'subscription_id' => $prior->subscriptionId,
                            'prior_revision' => $prior->revision,
                            'proposed_revision' => $prior->revision + 1,
                            'scope_digest' => $digest,
                            'source_manifest_digest' => $input['source_manifest_digest'],
                            'owner_user_id' => $owner->getKey(),
                            'consented' => $input['decision'] === 'consent',
                            'recorded_at_epoch' => $now,
                            'expires_at_epoch' => $now + 86400,
                        ]);
                    }
                    $latest = $central->table(self::TABLE)->where('tenant_id', $tenantId)
                        ->where('subscription_id', $prior->subscriptionId)->where('scope_digest', $digest)
                        ->orderByDesc('sequence')->first();
                    $status = $latest === null ? 'missing' : (
                        ! in_array($latest->consented, [true, 1, '1'], true) ? 'withdrawn' : (
                            (int) $latest->expires_at_epoch <= $now || (int) $latest->recorded_at_epoch > $now
                                || (string) $latest->owner_user_id !== (string) $owner->getKey() ? 'expired' : 'consented'
                        )
                    );

                    return [
                        'scope_digest' => $digest,
                        'source_manifest_digest' => $input['source_manifest_digest'],
                        'current' => $before,
                        'proposed' => $after,
                        'decision_status' => $status,
                        'purpose' => 'edition_transition_review',
                        'transfer_authorized' => false,
                    ];
                });
        } catch (LogicException) {
            abort(409, 'No current edition transition review is available.');
        }

        if ($request->acceptsHtml() && ! $request->expectsJson()) {
            return response()->view('pharmacy.subscription.edition-transition', ['review' => $result])
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json($result)->header('Cache-Control', 'private, no-store');
    }
}
