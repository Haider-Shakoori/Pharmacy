<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\PlatformAdmin;
use App\Services\Subscriptions\DurableTrialHistory;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

final class TrialHistoryReviewController extends Controller
{
    private function authorizeReviewer(Request $request): PlatformAdmin
    {
        abort_unless(config('license_trial_review.enabled') === true, 404);
        $admin = $request->user('platform');
        abort_unless($admin instanceof PlatformAdmin && $admin->is_active
            && in_array((string) $admin->getKey(), config('license_trial_review.admin_ids', []), true), 403);

        return $admin;
    }

    public function index(Request $request)
    {
        $this->authorizeReviewer($request);
        $reviews = DB::connection('central')->table('license_trial_reviews')
            ->select('id', 'tenant_id', 'kind', 'status', 'created_epoch', 'approved_until')
            ->orderByDesc('created_epoch')->paginate(25);

        return response()->view('platform.license-security.trial-reviews', compact('reviews'))
            ->header('Cache-Control', 'private, no-store');
    }

    public function decide(Request $request, string $review, DurableTrialHistory $history)
    {
        $admin = $this->authorizeReviewer($request);
        $data = $request->validate([
            'decision' => 'required|in:approved,rejected',
            'reason' => 'required|in:verified_distinct_pharmacy,verified_device_transfer,insufficient_evidence',
            'confirm' => 'accepted',
        ]);
        $history->decide(DB::connection('central'), $review, (string) $admin->getKey(), $data['decision'], $data['reason'], now()->getTimestamp());

        return back()->with('success', 'Trial review decision recorded.');
    }
}
