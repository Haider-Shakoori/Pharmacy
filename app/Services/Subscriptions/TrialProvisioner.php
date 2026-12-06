<?php

namespace App\Services\Subscriptions;

use App\Enums\SubscriptionStatus;
use App\Models\Business;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\Tenant;
use App\Services\Licensing\LicenseKeyService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TrialProvisioner
{
    public function __construct(
        private readonly LicenseKeyService $licenseKeys,
        private readonly DurableTrialHistory $history,
    ) {}

    public function provision(Tenant $tenant): string
    {
        $tenant->refresh()->loadMissing('business');

        if ($tenant->provisioning_status !== 'application_ready') {
            throw ValidationException::withMessages([
                'trial' => 'The pharmacy must be fully provisioned before its hosted trial can start.',
            ]);
        }

        $db = DB::connection('central');
        $key = $db->transaction(function () use ($tenant, $db): ?string {
            $business = Business::query()->lockForUpdate()->findOrFail($tenant->business->id);

            if ($business->trial_used_at !== null || $this->history->used($db, (string) $tenant->id)) {
                throw ValidationException::withMessages([
                    'trial' => 'This pharmacy has already used its hosted trial.',
                ]);
            }

            if ($business->subscription()->exists()) {
                throw ValidationException::withMessages([
                    'trial' => 'This pharmacy already has a subscription. Cancel or manage it instead of starting a trial.',
                ]);
            }

            // Eloquent stores naive datetime values in the application timezone.
            // Retain the same UTC instant when persisting the trial window.
            $now = CarbonImmutable::now('UTC')->setTimezone(config('app.timezone'));
            if (! $this->history->allowEvidence($db, (string) $tenant->id, 'registration_alias', strtolower(trim($business->slug)), $now->getTimestamp())) {
                return null;
            }

            $plan = Plan::query()->firstOrCreate(
                ['code' => 'TRIAL'],
                [
                    'name' => '7-Day Trial',
                    'description' => 'One-time hosted evaluation plan for newly provisioned pharmacies.',
                    'price' => 0,
                    'currency' => 'AFN',
                    'billing_period' => 'monthly',
                    'max_users' => 5,
                    'max_android_devices' => 2,
                    'max_windows_devices' => 1,
                    'max_branches' => 1,
                    'offline_grace_days' => (int) config('pharmacy.trial.days', 7),
                    'features' => [],
                    'is_active' => true,
                    'sort_order' => 0,
                ],
            );

            $subscription = Subscription::query()->create([
                'business_id' => $business->id,
                'plan_id' => $plan->id,
                'status' => SubscriptionStatus::Trial,
                'trial_started_at' => $now,
                'trial_ends_at' => $now->addSeconds(DurableTrialHistory::SECONDS),
                'starts_at' => $now,
                'auto_renew' => false,
                'notes' => 'One-time hosted trial started by the platform operator after provisioning.',
            ]);

            $this->history->record($db, (string) $tenant->id, (string) $subscription->id, $now->getTimestamp());
            $business->update(['trial_used_at' => $now]);

            return $this->licenseKeys->rotate($subscription);
        });

        if ($key === null) {
            throw ValidationException::withMessages(['trial' => 'This registration requires platform trial review.']);
        }

        return $key;
    }
}
