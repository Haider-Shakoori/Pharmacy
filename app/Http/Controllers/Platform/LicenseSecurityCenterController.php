<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Services\Subscriptions\LicenseSecuritySummary;
use App\Services\Subscriptions\ReleasedQuotaUsage;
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

        return response()->view('platform.license-security.index', [
            ...$summary->read($page, $canReviewTrials, $subscription),
            'subscriptionScope' => $subscription?->getKey(),
            'releasedUsage' => $releasedUsage,
            'canReviewTrials' => $canReviewTrials,
        ])
            ->header('Cache-Control', 'private, no-store');
    }
}
