<?php

namespace App\Services\Subscriptions;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionEdition;
use App\Enums\SubscriptionStatus;
use App\Models\EntitlementConfigurationAudit;
use App\Models\LicenseActivation;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Builder;

final class LicenseSecuritySummary
{
    public const MAX_PAGE = 1000;

    public function read(int $page): array
    {
        $statuses = [];
        foreach (SubscriptionStatus::cases() as $status) {
            $statuses[$status->value] = 0;
        }
        $statusCounts = Subscription::query()->toBase()
            ->whereIn('status', array_keys($statuses))
            ->selectRaw('status, COUNT(*) as total')->groupBy('status')->pluck('total', 'status');
        foreach ($statusCounts as $status => $count) {
            $statuses[$status] = (int) $count;
        }

        $registrations = LicenseActivation::query()->whereNull('revoked_at')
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

        return compact('statuses', 'registrationCount', 'staleCount', 'audits');
    }
}
