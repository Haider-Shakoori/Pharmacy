<?php

namespace App\Http\Controllers\Platform;

use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Platform\SaveEntitlementConfigurationRequest;
use App\Models\Plan;
use App\Models\Tenant;
use App\Services\Subscriptions\EntitlementConfigurationService;
use App\Services\Subscriptions\EntitlementResolver;
use App\Services\Subscriptions\EntitlementRevisionConflict;
use App\Services\Subscriptions\ReleasedQuotaUsage;
use App\Services\Subscriptions\SubscriptionHealthService;
use App\Support\EntitlementAdminAccess;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;
use InvalidArgumentException;

final class EntitlementConfigurationController extends Controller
{
    public function editPlan(Plan $plan, EntitlementResolver $resolver): View
    {
        $this->authorizeScope('plans');
        $current = $resolver->resolveSubscription($plan->getRawOriginal('entitlement_template'))?->toArray();

        return view('platform.entitlements.edit', [
            'scope' => 'plans', 'label' => $plan->name, 'current' => $current,
            'proposal' => $current, 'usage' => null, 'health' => null,
            'back' => route('platform.plans.edit', $plan),
            'action' => route('platform.entitlements.plans.update', $plan),
        ]);
    }

    public function editCustomer(Tenant $tenant, EntitlementResolver $resolver, SubscriptionHealthService $health, ReleasedQuotaUsage $releasedUsage): View
    {
        $this->authorizeScope('customers');
        $subscription = $tenant->business?->subscription;
        abort_if($subscription === null, 404);
        $current = $resolver->resolveSubscription($subscription->getRawOriginal('entitlement_snapshot'))?->toArray();
        $end = $subscription->status === SubscriptionStatus::Trial
            ? $subscription->trial_ends_at
            : $subscription->ends_at;
        $template = $resolver->resolveSubscription($subscription->plan?->getRawOriginal('entitlement_template'))?->toArray();
        $activationCounts = $subscription->license?->activations()
            ->whereNull('revoked_at')->selectRaw('platform, count(*) as total')
            ->groupBy('platform')->pluck('total', 'platform');

        return view('platform.entitlements.edit', [
            'scope' => 'customers', 'label' => $tenant->name ?: ($tenant->slug ?: (string) $tenant->getKey()), 'current' => $current,
            'proposal' => $current ?? $template,
            'usage' => collect(['windows', 'android', 'ios'])->mapWithKeys(
                fn (string $platform) => ["max_{$platform}_devices" => (int) ($activationCounts[$platform] ?? 0)]
            )->all(),
            'releasedUsage' => $releasedUsage->read($tenant, $subscription),
            'health' => [
                'status' => $subscription->status->value,
                'effective' => $health->forSubscription($subscription)->value,
                'ends' => $end?->toDateString(),
            ],
            'back' => route('platform.subscriptions.edit', $tenant),
            'action' => route('platform.entitlements.customers.update', $tenant),
        ]);
    }

    public function updatePlan(SaveEntitlementConfigurationRequest $request, Plan $plan, EntitlementConfigurationService $writer): RedirectResponse
    {
        try {
            $writer->savePlanTemplate($plan, $request->user('platform'), $request->contract(), (int) $request->validated('revision'), $request->validated('reason'));
        } catch (EntitlementRevisionConflict) {
            return redirect()->route('platform.entitlements.plans.edit', $plan)->withErrors(['entitlements' => __('entitlement_admin.stale')]);
        } catch (InvalidArgumentException) {
            return back()->withInput()->withErrors(['entitlements' => __('entitlement_admin.invalid')]);
        }

        return redirect()->route('platform.entitlements.plans.edit', $plan)->with('success', __('entitlement_admin.saved'));
    }

    public function updateCustomer(SaveEntitlementConfigurationRequest $request, Tenant $tenant, EntitlementConfigurationService $writer): RedirectResponse
    {
        $subscription = $tenant->business?->subscription;
        abort_if($subscription === null, 404);

        try {
            $writer->saveSubscriptionSnapshot(
                $subscription, $request->user('platform'), $request->contract(),
                (int) $request->validated('revision'), $request->validated('reason'), $request->boolean('confirmed')
            );
        } catch (EntitlementRevisionConflict) {
            return redirect()->route('platform.entitlements.customers.edit', $tenant)->withErrors(['entitlements' => __('entitlement_admin.stale')]);
        } catch (InvalidArgumentException) {
            return back()->withInput()->withErrors(['entitlements' => __('entitlement_admin.invalid')]);
        }

        return redirect()->route('platform.entitlements.customers.edit', $tenant)->with('success', __('entitlement_admin.saved'));
    }

    private function authorizeScope(string $scope): void
    {
        abort_unless(config('entitlement_admin.enabled') === true, 404);
        abort_unless(EntitlementAdminAccess::allows(auth('platform')->user(), $scope), 403);
    }
}
