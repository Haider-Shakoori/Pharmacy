<?php

namespace App\Services\Licensing;

use DateInterval;
use DateTimeImmutable;
use DateTimeZone;

final class RenewalReminderPolicy
{
    private const DAY = 86_400;

    public const TRIAL_FINAL_HOURS = 6;

    /**
     * Inputs are authoritative contract bounds and independently trusted time
     * (null if unavailable). This does not renew, expire or restrict access.
     */
    public function evaluate(
        RenewalReminderTerm $term,
        ?DateTimeImmutable $startsAt,
        ?DateTimeImmutable $expiresAt,
        ?DateTimeImmutable $trustedNow,
    ): RenewalReminder {
        if ($startsAt === null || $expiresAt === null || $trustedNow === null || $expiresAt <= $startsAt) {
            return new RenewalReminder(null, null, null);
        }

        $utc = new DateTimeZone('UTC');
        $startsAt = $startsAt->setTimezone($utc);
        $expiresAt = $expiresAt->setTimezone($utc);
        $now = $trustedNow->setTimezone($utc);

        if ($now >= $expiresAt) {
            return new RenewalReminder(null, 0, 100);
        }

        $remaining = (int) ceil(self::secondsBetween($now, $expiresAt));
        if ($now < $startsAt) {
            return new RenewalReminder(null, $remaining, 0);
        }

        $total = self::secondsBetween($startsAt, $expiresAt);
        $elapsed = self::secondsBetween($startsAt, $now);

        // 100% represents the actual endpoint, not a rounded near-expiry value.
        $progress = min(99, max(0, (int) floor(100 * $elapsed / $total)));
        $thresholds = match ($term) {
            RenewalReminderTerm::Annual => [
                self::DAY => RenewalReminderMilestone::AnnualOneDay,
                3 * self::DAY => RenewalReminderMilestone::AnnualThreeDays,
                7 * self::DAY => RenewalReminderMilestone::AnnualSevenDays,
                15 * self::DAY => RenewalReminderMilestone::AnnualFifteenDays,
                30 * self::DAY => RenewalReminderMilestone::AnnualThirtyDays,
            ],
            RenewalReminderTerm::Trial => [
                self::TRIAL_FINAL_HOURS * 3_600 => RenewalReminderMilestone::TrialFinalHours,
                self::DAY => RenewalReminderMilestone::TrialOneDay,
                3 * self::DAY => RenewalReminderMilestone::TrialThreeDays,
            ],
        };

        foreach ($thresholds as $seconds => $milestone) {
            if ($now >= $expiresAt->sub(new DateInterval("PT{$seconds}S"))) {
                return new RenewalReminder($milestone, $remaining, $progress);
            }
        }

        return new RenewalReminder(null, $remaining, $progress);
    }

    private static function secondsBetween(DateTimeImmutable $earlier, DateTimeImmutable $later): float
    {
        return ($later->getTimestamp() - $earlier->getTimestamp())
            + ((int) $later->format('u') - (int) $earlier->format('u')) / 1_000_000;
    }
}
