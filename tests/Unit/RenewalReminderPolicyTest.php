<?php

namespace Tests\Unit;

use App\Services\Licensing\RenewalReminderMilestone;
use App\Services\Licensing\RenewalReminderPolicy;
use App\Services\Licensing\RenewalReminderTerm;
use DateInterval;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RenewalReminderPolicyTest extends TestCase
{
    #[DataProvider('thresholdCases')]
    public function test_exact_boundaries_and_highest_milestone(
        RenewalReminderTerm $term,
        int $seconds,
        ?RenewalReminderMilestone $expected,
    ): void {
        $end = new DateTimeImmutable('2028-01-01T00:00:00Z');
        $start = $end->sub(new DateInterval($term === RenewalReminderTerm::Trial ? 'P7D' : 'P365D'));
        $now = $end->sub(new DateInterval("PT{$seconds}S"));
        $data = (new RenewalReminderPolicy)->evaluate($term, $start, $end, $now);

        self::assertSame($expected, $data->milestone);
        self::assertSame($seconds, $data->remainingSeconds);
    }

    public static function thresholdCases(): iterable
    {
        $day = 86_400;
        $annual = RenewalReminderTerm::Annual;
        $trial = RenewalReminderTerm::Trial;
        yield 'annual before window' => [$annual, 30 * $day + 1, null];
        yield 'annual 30 days' => [$annual, 30 * $day, RenewalReminderMilestone::AnnualThirtyDays];
        yield 'annual 15 days' => [$annual, 15 * $day, RenewalReminderMilestone::AnnualFifteenDays];
        yield 'annual 7 days' => [$annual, 7 * $day, RenewalReminderMilestone::AnnualSevenDays];
        yield 'annual 3 days' => [$annual, 3 * $day, RenewalReminderMilestone::AnnualThreeDays];
        yield 'annual just before one-day threshold' => [$annual, $day + 1, RenewalReminderMilestone::AnnualThreeDays];
        yield 'annual 1 day' => [$annual, $day, RenewalReminderMilestone::AnnualOneDay];
        yield 'annual exact expiry' => [$annual, 0, null];
        yield 'trial before window' => [$trial, 3 * $day + 1, null];
        yield 'trial 3 days' => [$trial, 3 * $day, RenewalReminderMilestone::TrialThreeDays];
        yield 'trial 1 day' => [$trial, $day, RenewalReminderMilestone::TrialOneDay];
        yield 'trial before final hours' => [$trial, 21_601, RenewalReminderMilestone::TrialOneDay];
        yield 'trial 6 hours' => [$trial, 21_600, RenewalReminderMilestone::TrialFinalHours];
        yield 'trial exact expiry' => [$trial, 0, null];
    }

    public function test_progress_clamps_and_follows_exact_end_not_rounding(): void
    {
        $start = new DateTimeImmutable('2027-12-25T00:00:00Z');
        $end = $start->add(new DateInterval('P7D'));
        $guard = new RenewalReminderPolicy;
        $term = RenewalReminderTerm::Trial;

        self::assertSame(0, $guard->evaluate($term, $start, $end, $start->sub(new DateInterval('P1D')))->elapsedPercent);
        self::assertSame(0, $guard->evaluate($term, $start, $end, $start)->elapsedPercent);
        self::assertSame(50, $guard->evaluate($term, $start, $end, $start->add(new DateInterval('PT302400S')))->elapsedPercent);
        self::assertSame(99, $guard->evaluate($term, $start, $end, new DateTimeImmutable('2027-12-31T23:59:59.999999Z'))->elapsedPercent);
        self::assertSame(100, $guard->evaluate($term, $start, $end, $end)->elapsedPercent);
        self::assertSame(100, $guard->evaluate($term, $start, $end, $end->add(new DateInterval('P1D')))->elapsedPercent);
    }

    public function test_progress_and_alerts_are_the_same_when_display_timezone_changes(): void
    {
        $start = new DateTimeImmutable('2027-11-01T12:00:00Z');
        $end = $start->add(new DateInterval('P7D'));
        $now = $end->sub(new DateInterval('P1D'));
        $guard = new RenewalReminderPolicy;
        $term = RenewalReminderTerm::Trial;
        $utc = $guard->evaluate($term, $start, $end, $now);
        $mixed = $guard->evaluate($term, $start->setTimezone(new DateTimeZone('Asia/Kabul')), $end->setTimezone(new DateTimeZone('America/New_York')), $now);

        self::assertEquals($utc, $mixed);
        self::assertSame(RenewalReminderMilestone::TrialOneDay, $mixed->milestone);
        self::assertSame(86_400, $mixed->remainingSeconds);
    }

    public function test_missing_trust_or_invalid_bounds_do_not_infer_clock_or_progress(): void
    {
        $start = new DateTimeImmutable('2027-12-25T00:00:00Z');
        $end = $start->add(new DateInterval('P7D'));
        $guard = new RenewalReminderPolicy;

        foreach ([
            $guard->evaluate(RenewalReminderTerm::Trial, $start, $end, null),
            $guard->evaluate(RenewalReminderTerm::Trial, $end, $start, $end),
            $guard->evaluate(RenewalReminderTerm::Trial, $start, null, $start),
        ] as $unknown) {
            self::assertNull($unknown->milestone);
            self::assertNull($unknown->remainingSeconds);
            self::assertNull($unknown->elapsedPercent);
        }
    }
}
