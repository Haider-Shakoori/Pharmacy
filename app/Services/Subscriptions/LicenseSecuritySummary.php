<?php

namespace App\Services\Subscriptions;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionEdition;
use App\Enums\SubscriptionStatus;
use App\Models\EntitlementConfigurationAudit;
use App\Models\LicenseActivation;
use App\Models\LicenseSupportAction;
use App\Models\Subscription;
use App\Services\Licensing\LicenseLeaseObservations;
use App\Services\Licensing\StandaloneInstallationAllocation;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

final class LicenseSecuritySummary
{
    public const MAX_PAGE = 1000;

    private const PLATFORMS = ['windows', 'android', 'ios'];

    private const SUPPORT_ACTIONS = [
        'windows_reassigned',
        'force_sign_out',
        'device_revoked',
        'released_device_revoked',
        'released_subscription_suspend',
        'released_subscription_reactivate',
        'released_subscription_renew',
        'connected_windows_key_issued',
        'standalone_allocation_reserved',
        'standalone_allocation_key_issued',
        'standalone_allocation_transferred',
    ];

    public function read(int $page, bool $canReviewTrials = false, ?Subscription $subscription = null): array
    {
        $subscriptionId = $subscription === null ? null : (string) $subscription->getKey();
        $statuses = [];
        foreach (SubscriptionStatus::cases() as $status) {
            $statuses[$status->value] = 0;
        }
        $statusCounts = Subscription::query()
            ->when($subscriptionId !== null, fn (Builder $query) => $query->whereKey($subscriptionId))->toBase()
            ->whereIn('status', array_keys($statuses))
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        foreach ($statusCounts as $status => $count) {
            $statuses[$status] = (int) $count;
        }

        $registrations = LicenseActivation::query()
            ->when($subscriptionId !== null, fn (Builder $query) => $query->whereHas('license', fn (Builder $license) => $license->where('subscription_id', $subscriptionId)))
            ->whereNull('revoked_at')
            ->whereHas('license', fn (Builder $query) => $query
                ->where('status', LicenseStatus::Active->value)->whereNull('revoked_at'));
        $registrationCount = (clone $registrations)->count();
        $staleBefore = now()->subHours(PlatformSubscriptionMonitoringService::DEVICE_STALE_AFTER_HOURS);
        $staleCount = (clone $registrations)
            ->where(function (Builder $query) use ($staleBefore): void {
                $query->where('last_seen_at', '<=', $staleBefore)
                    ->orWhere(fn (Builder $fallback) => $fallback->whereNull('last_seen_at')
                        ->where(fn (Builder $activated) => $activated->whereNull('activated_at')
                            ->orWhere('activated_at', '<=', $staleBefore)));
            })->count();

        $audits = EntitlementConfigurationAudit::query()
            ->whereIn('target_type', ['plan', 'subscription'])
            ->when($subscriptionId !== null, fn (Builder $query) => $query->where('target_type', 'subscription')->where('target_id', $subscriptionId))
            ->orderByDesc('id')
            ->simplePaginate(25, [
                'target_type', 'previous_revision', 'new_revision',
                'previous_edition', 'new_edition', 'reason', 'created_at',
            ], 'page', $page);

        $audits->through(static fn (EntitlementConfigurationAudit $event): array => [
            'target' => $event->target_type === 'plan' ? 'plan' : 'subscription',
            'from' => (int) $event->previous_revision,
            'to' => (int) $event->new_revision,
            'previous_edition' => SubscriptionEdition::tryFrom((string) $event->previous_edition)?->value,
            'new_edition' => SubscriptionEdition::tryFrom((string) $event->new_edition)?->value,
            'reason' => in_array($event->reason, EntitlementConfigurationService::REASONS, true) ? $event->reason : null,
            'recorded_at' => $event->created_at?->copy()->utc()->format('Y-m-d H:i'),
        ]);

        $audits->hasMorePagesWhen($page < self::MAX_PAGE && $audits->hasMorePages());

        if ($subscriptionId !== null) {
            $audits->appends(['subscription_id' => $subscriptionId]);
        }

        $devicePlatforms = $this->devicePlatforms($registrations, $subscriptionId);
        $supportEvents = $this->supportEvents($subscriptionId);
        $allocationSummary = $this->allocationSummary($subscriptionId);
        $trialSummary = $canReviewTrials ? $this->trialSummary($subscription) : null;

        $leaseObservations = $subscription === null ? null : $this->leaseObservations($subscription);

        return compact(
            'statuses', 'registrationCount', 'staleCount', 'audits',
            'devicePlatforms', 'supportEvents', 'allocationSummary', 'trialSummary', 'leaseObservations',
        );
    }

    private function leaseObservations(Subscription $subscription): ?array
    {
        $tenantId = $subscription->business?->tenant_id;
        if (config('license_security.lease_observations_enabled') !== true || $tenantId === null
            || ! Schema::connection('central')->hasTable(LicenseLeaseObservations::TABLE)) {
            return null;
        }

        return DB::connection('central')->table(LicenseLeaseObservations::TABLE)
            ->where('subscription_id', $subscription->getKey())->where('tenant_id', $tenantId)
            ->whereIn('platform', self::PLATFORMS)
            ->orderByDesc('issued_at_epoch')->orderByDesc('id')->limit(25)
            ->get(['platform', 'entitlement_version', 'issued_at_epoch', 'expires_at_epoch', 'last_verified_at_epoch'])
            ->map(static fn (object $row): array => [
                'platform' => $row->platform,
                'revision' => (int) $row->entitlement_version,
                'issued' => CarbonImmutable::createFromTimestampUTC((int) $row->issued_at_epoch)->format('Y-m-d H:i:s'),
                'expires' => CarbonImmutable::createFromTimestampUTC((int) $row->expires_at_epoch)->format('Y-m-d H:i:s'),
                'verified' => $row->last_verified_at_epoch === null ? null
                    : CarbonImmutable::createFromTimestampUTC((int) $row->last_verified_at_epoch)->format('Y-m-d H:i:s'),
            ])->all();
    }

    private function devicePlatforms(Builder $registrations, ?string $subscriptionId): array
    {
        $active = (clone $registrations)->toBase()
            ->selectRaw('platform, COUNT(*) as total')->groupBy('platform')->pluck('total', 'platform');
        $revoked = LicenseActivation::query()
            ->when($subscriptionId !== null, fn (Builder $query) => $query->whereHas('license', fn (Builder $license) => $license->where('subscription_id', $subscriptionId)))
            ->whereNotNull('revoked_at')->toBase()
            ->selectRaw('platform, COUNT(*) as total')->groupBy('platform')->pluck('total', 'platform');
        $enrolled = Schema::connection('central')->hasTable('license_device_keys')
            ? (clone $registrations)->toBase()
                ->join('license_device_keys', 'license_device_keys.activation_id', '=', 'license_activations.id')
                ->selectRaw('license_activations.platform as platform, COUNT(*) as total')
                ->groupBy('license_activations.platform')->pluck('total', 'platform')
            : null;

        $platforms = [];
        foreach ([...self::PLATFORMS, 'other'] as $platform) {
            $other = $platform === 'other';
            $platforms[$platform] = [
                'active' => $other ? (int) $active->except(self::PLATFORMS)->sum() : (int) ($active[$platform] ?? 0),
                'revoked' => $other ? (int) $revoked->except(self::PLATFORMS)->sum() : (int) ($revoked[$platform] ?? 0),
                'enrolled' => $enrolled === null ? null : ($other
                    ? (int) $enrolled->except(self::PLATFORMS)->sum()
                    : (int) ($enrolled[$platform] ?? 0)),
            ];
        }

        return $platforms;
    }

    private function supportEvents(?string $subscriptionId): array
    {
        return LicenseSupportAction::query()
            ->when($subscriptionId !== null, fn (Builder $query) => $query->whereHas('license', fn (Builder $license) => $license->where('subscription_id', $subscriptionId)))
            ->whereIn('action', self::SUPPORT_ACTIONS)->orderByDesc('id')->limit(25)
            ->get(['action', 'created_at'])
            ->map(static fn (LicenseSupportAction $event): array => [
                'action' => in_array($event->action, self::SUPPORT_ACTIONS, true) ? $event->action : null,
                'recorded_at' => $event->created_at?->copy()->utc()->format('Y-m-d H:i'),
            ])->all();
    }

    private function allocationSummary(?string $subscriptionId): ?array
    {
        if (! Schema::connection('central')->hasTable(StandaloneInstallationAllocation::TABLE)) {
            return null;
        }

        $row = DB::connection('central')->table(StandaloneInstallationAllocation::TABLE)
            ->when($subscriptionId !== null, fn ($query) => $query->where('subscription_id', $subscriptionId))
            ->selectRaw('COUNT(*) as installations, SUM(max_active_users) as users, SUM(max_branches) as branches, SUM(max_lan_terminals) as lan')
            ->first();

        return [
            'installations' => (int) $row->installations,
            'users' => (int) $row->users,
            'branches' => (int) $row->branches,
            'lan' => (int) $row->lan,
        ];
    }

    private function trialSummary(?Subscription $subscription): ?array
    {
        $schema = Schema::connection('central');
        if (! $schema->hasTable('license_trial_history') || ! $schema->hasTable('license_trial_reviews')) {
            return null;
        }

        $central = DB::connection('central');

        $history = $central->table('license_trial_history');
        $reviews = $central->table('license_trial_reviews')->where('status', 'pending');
        if ($subscription !== null) {
            $tenantId = $subscription->business?->tenant_id;
            if ($tenantId === null) {
                return null;
            }
            $history->where('subscription_id', $subscription->getKey())->where('tenant_id', $tenantId);
            $reviews->where('tenant_id', $tenantId);
        }

        return [
            'trials_recorded' => $history->count(),
            'trials_pending_review' => $reviews->count(),
        ];
    }
}
