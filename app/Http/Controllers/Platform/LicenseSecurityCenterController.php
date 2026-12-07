<?php

namespace App\Http\Controllers\Platform;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionStatus;
use App\Http\Controllers\Controller;
use App\Models\CommercialEnrollment;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Services\Licensing\ConnectedWindowsActivationGrant;
use App\Services\Licensing\ReleasedSubscriptionSupport;
use App\Services\Subscriptions\LicenseSecuritySummary;
use App\Services\Subscriptions\ReleasedQuotaUsage;
use App\Support\EntitlementAdminAccess;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;

final class LicenseSecurityCenterController extends Controller
{
    public function __invoke(Request $request, LicenseSecuritySummary $summary, ReleasedQuotaUsage $usage): Response
    {
        abort_unless(config('entitlement_admin.enabled') === true && config('license_security.read_enabled') === true, 404);

        $admin = $request->user('platform');
        abort_unless($admin instanceof PlatformAdmin && $admin->is_active
            && in_array((string) $admin->getKey(), (array) config('license_security.read_admin_ids', []), true), 403);

        $page = $request->integer('page', 1);
        abort_if($page < 1 || $page > LicenseSecuritySummary::MAX_PAGE, 404);

        // Scope is explicit and validated only after platform authorization.
        // An invalid or missing selected subscription must never fall back to the global view.
        $scope = $request->query('subscription_id');
        abort_if($scope !== null && (! is_string($scope) || ! Str::isUlid($scope)), 404);
        $subscription = $scope === null ? null : Subscription::query()->findOrFail($scope);

        $canReviewTrials = config('license_trial_review.enabled') === true
            && in_array((string) $admin->getKey(), (array) config('license_trial_review.admin_ids', []), true);

        $tenant = $subscription?->business?->tenant;
        $releasedUsage = $tenant === null ? null : $usage->read($tenant, $subscription);

        $management = null;
        if ($subscription !== null && $tenant !== null && $releasedUsage !== null) {
            $subscription->loadMissing('license', 'plan');
            $license = $subscription->license;
            $canWrite = ReleasedSubscriptionSupport::allows($admin);
            $paid = $subscription->ends_at !== null && $subscription->trial_started_at === null && $subscription->trial_ends_at === null;
            $liveLicense = $license !== null && $license->status === LicenseStatus::Active && $license->revoked_at === null;
            $enrollment = $canWrite ? CommercialEnrollment::query()->where('business_id', $subscription->business_id)->first() : null;
            $management = [
                'tenant_id' => (string) $tenant->id,
                'status' => $subscription->status->value,
                'expiry' => $subscription->ends_at?->getTimestamp() ?? 0,
                'expiry_display' => $subscription->ends_at?->copy()->utc()->toDateTimeString(),
                'revision' => $releasedUsage['revision'],
                'license_version' => $license?->version,
                'lifecycle_revision' => $license === null ? 0 : ReleasedSubscriptionSupport::revision((string) $license->id),
                'term_months' => $enrollment === null ? $subscription->plan?->billing_period->months() : 12,
                'renewal_amount' => $enrollment?->renewal_amount,
                'renewal_currency' => $enrollment?->currency,
                'can_suspend' => $canWrite && $liveLicense && $subscription->status === SubscriptionStatus::Active,
                'can_reactivate' => $canWrite && $liveLicense && $subscription->status === SubscriptionStatus::Suspended
                    && $subscription->ends_at?->isFuture() && ! $subscription->starts_at?->isFuture(),
                'can_renew' => $canWrite && $liveLicense && $paid && $subscription->plan !== null
                    && in_array($subscription->status, [SubscriptionStatus::Active, SubscriptionStatus::Expired, SubscriptionStatus::Suspended], true),
                'can_support' => $canWrite && $liveLicense,
                'can_connected' => $canWrite && $liveLicense && ConnectedWindowsActivationGrant::enabled()
                    && in_array($releasedUsage['edition'], ['all_in_one', 'custom'], true),
                'can_standalone' => $canWrite && $liveLicense && $releasedUsage['edition'] === 'desktop_only',
                'can_edit' => EntitlementAdminAccess::allows($admin, 'customers'),
                'can_review' => config('entitlement_successors.enabled') === true
                    && in_array((string) $admin->id, (array) config('entitlement_successors.admin_ids', []), true),
            ];
        }

        return response()->view('platform.license-security.index', [
            ...$summary->read($page, $canReviewTrials, $subscription),
            'subscriptionScope' => $subscription?->getKey(),
            'releasedUsage' => $releasedUsage,
            'canReviewTrials' => $canReviewTrials,
            'management' => $management,
        ])
            ->header('Cache-Control', 'private, no-store');
    }
}
