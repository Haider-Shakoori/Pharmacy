<?php

namespace App\Services\Licensing;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionStatus;
use App\Enums\TenantStatus;
use App\Models\CommercialEnrollment;
use App\Models\CommercialPaymentReceipt;
use App\Models\LicenseSupportAction;
use App\Models\Plan;
use App\Models\PlatformAdmin;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Subscriptions\DarmaltoonCommercialBillingService;
use App\Services\Subscriptions\EntitlementPolicy;
use App\Services\Subscriptions\HostedReleasedPolicyAuthority;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Central-only lifecycle changes under the exact released publication locks. */
final readonly class ReleasedSubscriptionSupport
{
    public const ACTIONS = ['suspend', 'reactivate', 'renew'];

    public const EVENTS = ['released_subscription_suspend', 'released_subscription_reactivate', 'released_subscription_renew'];

    public const REASONS = ['customer_request', 'security_incident', 'contract_change', 'payment_confirmed'];

    public function __construct(
        private HostedReleasedPolicyAuthority $authority,
        private DarmaltoonCommercialBillingService $billing,
    ) {}

    public static function allows(mixed $actor): bool
    {
        return config('entitlement_admin.enabled') === true
            && config('license_security.write_enabled') === true
            && $actor instanceof PlatformAdmin && $actor->is_active
            && in_array((string) $actor->id, (array) config('license_security.write_admin_ids', []), true);
    }

    public static function revision(string $licenseId): int
    {
        $events = LicenseSupportAction::query()->where('license_id', $licenseId)->whereIn('action', self::EVENTS);
        if ($events->getConnection()->transactionLevel() > 0) {
            return $events->lockForUpdate()->get(['id'])->count();
        }

        return $events->count();
    }

    public function apply(Subscription $subscription, PlatformAdmin $actor, array $input): void
    {
        if (! self::allows($actor) || tenancy()->initialized) {
            throw new AuthorizationException;
        }
        $action = $input['action'];
        $reason = $input['reason'];
        if (! in_array($input['confirm'] ?? null, [true, 1, '1', 'yes', 'on', 'true'], true)
            || ! is_string($input['request_id'] ?? null) || ! Str::isUlid($input['request_id'])
            || ! in_array($action, self::ACTIONS, true) || ! in_array($reason, self::REASONS, true)
            || ($action === 'renew' && ! in_array($reason, ['payment_confirmed', 'contract_change'], true))
            || ($action !== 'renew' && $reason === 'payment_confirmed')) {
            throw ValidationException::withMessages(['action' => __('license_security.lifecycle_unavailable')]);
        }

        $tenant = $subscription->business?->tenant;
        if (! $tenant instanceof Tenant) {
            throw ValidationException::withMessages(['action' => __('license_security.lifecycle_unavailable')]);
        }

        try {
            $tenant->run(fn () => $this->authority->withReleased((string) $tenant->id, (string) $subscription->id,
                function (EntitlementPolicy $policy, Connection $central) use ($subscription, $actor, $input, $action, $reason, $tenant): void {
                    $current = Subscription::query()->lockForUpdate()->findOrFail($subscription->id);
                    $license = $current->license()->lockForUpdate()->firstOrFail();
                    $admin = PlatformAdmin::query()->lockForUpdate()->find($actor->id);
                    if (! self::allows($admin)) {
                        throw new AuthorizationException;
                    }

                    // Request identity is an audit row ID; never reuse it for another
                    // subscription or operation. Retries cannot extend expiry twice.
                    $previous = LicenseSupportAction::query()->whereKey($input['request_id'])->lockForUpdate()->first();
                    $event = 'released_subscription_'.$action;
                    if ($previous !== null) {
                        if ((string) $previous->license_id === (string) $license->id
                            && (string) $previous->platform_admin_id === (string) $admin->id
                            && $previous->action === $event && ($previous->metadata['reason_code'] ?? null) === $reason
                            && ($previous->metadata['before_status'] ?? null) === $input['expected_status']
                            && (int) ($previous->metadata['before_expiry'] ?? 0) === (int) $input['expected_expiry']
                            && (int) ($previous->metadata['entitlement_version'] ?? 0) === (int) $input['expected_revision']
                            && (int) ($previous->metadata['license_version'] ?? 0) === (int) $input['expected_license_version']
                            && (int) ($previous->metadata['lifecycle_revision'] ?? -1) === (int) $input['expected_lifecycle_revision']
                            && ($action !== 'renew' || ((int) ($previous->metadata['term_months'] ?? 0) === (int) ($input['expected_term_months'] ?? 0)
                                && ($reason === 'contract_change' || CommercialPaymentReceipt::query()
                                    ->whereKey($previous->metadata['receipt_id'] ?? '')
                                    ->where('payment_reference', trim($input['payment_reference'] ?? ''))->where('amount', $input['amount'] ?? 0)->exists())))) {
                            return;
                        }
                        throw ValidationException::withMessages(['action' => __('license_security.lifecycle_unavailable')]);
                    }

                    if ($license->status !== LicenseStatus::Active || $license->revoked_at !== null
                        || $tenant->fresh()->status !== TenantStatus::Active
                        || $current->status->value !== $input['expected_status']
                        || ($current->ends_at?->getTimestamp() ?? 0) !== (int) $input['expected_expiry']
                        || $policy->toArray()['entitlement_version'] !== (int) $input['expected_revision']
                        || $license->version !== (int) $input['expected_license_version']
                        || self::revision((string) $license->id) !== (int) $input['expected_lifecycle_revision']) {
                        throw ValidationException::withMessages(['action' => __('license_security.lifecycle_unavailable')]);
                    }

                    $before = $current->status->value;
                    $beforeExpiry = $current->ends_at?->getTimestamp();
                    $receipt = null;
                    if ($action === 'suspend' && $current->status === SubscriptionStatus::Active) {
                        $current->forceFill(['status' => SubscriptionStatus::Suspended])->save();
                        // Preserve registrations, keys, allocations and all audit rows.
                        // Connected sessions must authenticate again after reactivation.
                        $central->table('license_activations')->where('license_id', $license->id)
                            ->whereNull('revoked_at')->update([
                                'session_version' => $central->raw('session_version + 1'),
                                'current_user_id' => null, 'current_user_name' => null, 'current_user_email' => null,
                                'session_issued_at' => null, 'session_expires_at' => null, 'last_session_activity_at' => null,
                            ]);
                    } elseif ($action === 'reactivate' && $current->status === SubscriptionStatus::Suspended
                        && $current->ends_at?->isFuture() && ! $current->starts_at?->isFuture()) {
                        $current->forceFill(['status' => SubscriptionStatus::Active])->save();
                    } elseif ($action === 'renew' && in_array($current->status, [SubscriptionStatus::Active, SubscriptionStatus::Expired, SubscriptionStatus::Suspended], true)
                        && $current->ends_at !== null && $current->trial_started_at === null && $current->trial_ends_at === null) {
                        $enrollment = CommercialEnrollment::query()->where('business_id', $current->business_id)->lockForUpdate()->first();
                        $plan = Plan::query()->lockForUpdate()->findOrFail($current->plan_id);
                        $months = $enrollment === null ? $plan->billing_period->months() : 12;
                        if ($months !== (int) ($input['expected_term_months'] ?? 0)) {
                            throw ValidationException::withMessages(['action' => __('license_security.lifecycle_unavailable')]);
                        }
                        if ($enrollment !== null && $reason === 'payment_confirmed') {
                            $receipt = $this->billing->recordRenewal($tenant, $admin, trim($input['payment_reference'] ?? ''), (string) ($input['amount'] ?? ''));
                            $current->refresh();
                        } elseif ($enrollment === null && $reason === 'contract_change') {
                            // Noncommercial contracts have no payment receipt workflow.
                            // Confirm one existing plan term, never fabricate a receipt.
                            $start = $current->ends_at->isFuture() ? $current->ends_at->copy() : now();
                            $current->forceFill([
                                'status' => $current->status === SubscriptionStatus::Suspended ? SubscriptionStatus::Suspended : SubscriptionStatus::Active,
                                'ends_at' => $start->addMonthsNoOverflow($months),
                            ])->save();
                        } else {
                            throw ValidationException::withMessages(['action' => __('license_security.lifecycle_unavailable')]);
                        }
                    } else {
                        throw ValidationException::withMessages(['action' => __('license_security.lifecycle_unavailable')]);
                    }

                    $audit = new LicenseSupportAction([
                        'license_id' => $license->id, 'platform_admin_id' => $admin->id,
                        'action' => $event, 'metadata' => [
                            'reason_code' => $reason, 'before_status' => $before, 'after_status' => $current->status->value,
                            'before_expiry' => $beforeExpiry, 'after_expiry' => $current->ends_at?->getTimestamp(),
                            'entitlement_version' => $policy->toArray()['entitlement_version'],
                            'license_version' => $license->version,
                            'lifecycle_revision' => (int) $input['expected_lifecycle_revision'],
                            'term_months' => $action === 'renew' ? (int) $input['expected_term_months'] : null,
                            'receipt_id' => $receipt?->id,
                        ],
                    ]);
                    $audit->id = $input['request_id'];
                    $audit->save();
                }));
        } finally {
            if (tenancy()->initialized) {
                tenancy()->end();
            }
        }
    }
}
