<?php

namespace App\Http\Controllers\Platform;

use App\Http\Controllers\Controller;
use App\Models\Subscription;
use App\Services\Licensing\ReleasedSubscriptionSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use LogicException;

final class ReleasedSubscriptionSupportController extends Controller
{
    public function __invoke(Request $request, Subscription $subscription, ReleasedSubscriptionSupport $support): JsonResponse|RedirectResponse
    {
        abort_unless(config('entitlement_admin.enabled') === true && config('license_security.write_enabled') === true, 404);
        $actor = $request->user('platform');
        abort_unless(ReleasedSubscriptionSupport::allows($actor), 403);
        $data = $request->validate([
            'action' => ['required', Rule::in(ReleasedSubscriptionSupport::ACTIONS)],
            'reason' => ['required', Rule::in(ReleasedSubscriptionSupport::REASONS)],
            'confirm' => ['required', 'accepted'],
            'request_id' => ['required', 'ulid'],
            'expected_status' => ['required', 'in:active,suspended,expired'],
            'expected_expiry' => ['required', 'integer', 'min:0'],
            'expected_revision' => ['required', 'integer', 'min:1'],
            'expected_license_version' => ['required', 'integer', 'min:1'],
            'expected_lifecycle_revision' => ['required', 'integer', 'min:0'],
            'expected_term_months' => ['exclude_unless:action,renew', 'required', 'integer', Rule::in([1, 3, 12])],
            'payment_reference' => ['exclude_unless:reason,payment_confirmed', 'required', 'string', 'min:3', 'max:150'],
            'amount' => ['exclude_unless:reason,payment_confirmed', 'required', 'numeric', 'min:1', 'max:100000'],
        ]);
        try {
            $support->apply($subscription, $actor, $data);
        } catch (LogicException) {
            abort(409, __('license_security.lifecycle_unavailable'));
        }

        if ($request->expectsJson()) {
            return response()->json(['status' => 'recorded'])->header('Cache-Control', 'private, no-store');
        }

        return redirect()->route('platform.license-security.index', ['subscription_id' => $subscription->id])
            ->with('success', __('license_security.lifecycle_saved'))->header('Cache-Control', 'private, no-store');
    }
}
