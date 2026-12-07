<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\Tenant;
use App\Services\Subscriptions\EditionTransitionReview;
use App\Services\Subscriptions\EntitlementChangePreview;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\HostedEntitlementPublication;
use App\Services\Subscriptions\HostedEntitlementSuccessorPublisher;
use App\Services\Subscriptions\HostedEntitlementSuccessors;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use App\Services\Subscriptions\HostedRolloutPlanner;
use App\Services\Subscriptions\ReleasedPolicyExecutionScope;
use Illuminate\Database\Connection;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

final class HostedEntitlementSuccessorController extends Controller
{
    public function review(Request $request, Tenant $tenant, EntitlementResolver $resolver, HostedReleasedPolicyAuthority $authority,
        HostedEntitlementSuccessors $successors, ReleasedPolicyExecutionScope $scope): JsonResponse|Response
    {
        $this->authorizePreview($request);
        $manifest = $request->validate(['source_manifest_digest' => ['nullable', 'regex:/\\A[0-9a-f]{64}\\z/']])['source_manifest_digest'] ?? null;
        $subscription = $tenant->business?->subscription;
        abort_if($subscription === null, 404);
        abort_if(tenancy()->initialized, 409);
        try {
            $review = $tenant->run(fn (): array => $authority->withReleased((string) $tenant->id, (string) $subscription->id,
                function (EntitlementPolicy $current, Connection $central) use ($tenant, $subscription, $resolver, $scope, $successors, $manifest): array {
                    $prior = $scope->currentPublication($central, DB::connection('tenant'), (string) $tenant->id, (string) $subscription->id);
                    $stored = $central->table('subscriptions')->where('id', $subscription->id)->lockForUpdate()->value('entitlement_snapshot');
                    $staged = $resolver->resolveSubscription($stored);
                    if ($prior === null || $staged === null) {
                        throw new LogicException('No staged entitlement successor is available.');
                    }
                    $id = (string) Str::ulid();
                    $digest = HostedEntitlementPublication::reviewDigest($id, $prior->tenantId, $prior->subscriptionId, $prior->revision, $staged);
                    $next = HostedEntitlementPublication::request($id, $prior->tenantId, $prior->subscriptionId, $prior->revision, $staged, $digest);
                    $impact = app(EntitlementChangePreview::class)->inspectLocked($prior, $staged, $central, DB::connection('tenant'), $scope);
                    $transitionSupported = true;
                    try {
                        $successors->assertTransition($prior, $next);
                    } catch (InvalidArgumentException) {
                        $transitionSupported = false;
                    }

                    $topologyChanged = false;
                    foreach (['edition', 'web', 'desktop', 'mobile', 'desktop_cloud_sync'] as $field) {
                        $topologyChanged = $topologyChanged || $current->toArray()[$field] !== $staged->toArray()[$field];
                    }
                    $migrationReview = null;
                    if (($topologyChanged || $impact->requiresDataMigrationReview) && $manifest !== null) {
                        $migrationReview = app(EditionTransitionReview::class)->inspectLocked(
                            $prior, $staged, $central, DB::connection('tenant'), $manifest,
                        );
                    }

                    return [
                        'migration_review' => $migrationReview,
                        'topology_changed' => $topologyChanged,
                        'source_manifest_digest' => $manifest,
                        'publication_id' => $id,
                        'prior_revision' => $prior->revision,
                        'review_digest' => $digest,
                        'plan_digest' => (new HostedRolloutPlanner($next, $prior->digest))->digest(),
                        'current' => $current->toArray(),
                        'proposed' => $staged->toArray(),
                        'impact' => $impact,
                        'transition_supported' => $transitionSupported,
                        'publishable' => $transitionSupported && $impact->readyForReview() && ! $impact->requiresDataMigrationReview,
                    ];
                }));
        } catch (LogicException) {
            abort(409, 'No current successor is available to review.');
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }

        if ($request->acceptsHtml() && ! $request->expectsJson()) {
            return response()->view('platform.entitlements.successor-review', compact('review', 'tenant', 'subscription'))
                ->header('Cache-Control', 'private, no-store');
        }

        return response()->json($review)->header('Cache-Control', 'private, no-store');
    }

    public function __invoke(Request $request, Tenant $tenant, EntitlementResolver $resolver, HostedEntitlementSuccessorPublisher $publisher): JsonResponse|RedirectResponse
    {
        $this->authorizePreview($request);
        $input = $request->validate([
            'publication_id' => ['required', 'ulid'],
            'prior_revision' => ['required', 'integer', 'min:1', 'max:2147483646'],
            'review_digest' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'plan_digest' => ['required', 'regex:/\A[0-9a-f]{64}\z/'],
            'confirmed' => ['required', 'accepted'],
        ]);

        $subscription = $tenant->business?->subscription;
        abort_if($subscription === null, 404);
        abort_if(tenancy()->initialized, 409);
        try {
            $policy = $resolver->resolveSubscription($subscription->getRawOriginal('entitlement_snapshot'));
            abort_if($policy === null, 409, 'The staged successor is no longer available.');
            $publication = HostedEntitlementPublication::request(
                $input['publication_id'], (string) $tenant->id, (string) $subscription->id,
                (int) $input['prior_revision'], $policy, $input['review_digest'],
            );
            $releasedAt = $tenant->run(fn (): int => $publisher->publish($publication, $input['plan_digest']));
        } catch (LogicException) {
            abort(409, 'The approved successor no longer matches the current licensing evidence.');
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }

        if ($request->acceptsHtml() && ! $request->expectsJson()) {
            return redirect()->route('platform.license-security.index', ['subscription_id' => $subscription->id])
                ->with('success', __('license_security.lifecycle_saved'))->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['revision' => $publication->revision, 'released_at' => $releasedAt])
            ->header('Cache-Control', 'private, no-store');
    }

    private function authorizePreview(Request $request): void
    {
        abort_unless(config('entitlement_successors.enabled') === true, 404);
        $actor = $request->user('platform');
        abort_unless($actor instanceof PlatformAdmin && $actor->is_active
            && in_array((string) $actor->getKey(), (array) config('entitlement_successors.admin_ids', []), true), 403);
    }
}
