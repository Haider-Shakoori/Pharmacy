<?php

namespace Tests\Unit;

use App\Services\Subscriptions\RecordedPharmacyTrial;
use App\Services\Subscriptions\TrialEligibilityReview;
use App\Services\Subscriptions\TrialReviewDisposition;
use App\Services\Subscriptions\TrialReviewException;
use App\Services\Subscriptions\TrialReviewSignal;
use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

final class TrialEligibilityReviewTest extends TestCase
{
    private const PHARMACY = '01J00000000000000000000001';

    private const ATTEMPT = '01J00000000000000000000002';

    private const AUDIT = '01J00000000000000000000003';

    public function test_new_candidate_uses_server_time_and_a_seven_day_preview(): void
    {
        $serverNow = new DateTimeImmutable('2026-03-07 12:00:00 America/New_York');
        $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $serverNow, null);

        self::assertSame(TrialReviewDisposition::NewReviewCandidate, $review->disposition);
        self::assertSame(7 * 24 * 60 * 60, $review->proposedTrialEndsAt->getTimestamp() - $serverNow->getTimestamp());
        self::assertSame('UTC', $review->proposedTrialEndsAt->getTimezone()->getName());
        self::assertNull($review->existingTrialEndsAt);
        self::assertNull($review->exceptionAuditReference);
    }

    public function test_shared_network_and_minor_hardware_signals_do_not_stop_new_review(): void
    {
        $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), null, [
            TrialReviewSignal::SharedNetwork, TrialReviewSignal::MinorHardwareChange,
        ]);

        self::assertSame(TrialReviewDisposition::NewReviewCandidate, $review->disposition);
        self::assertNotNull($review->proposedTrialEndsAt);
    }

    public function test_confirmed_device_reuse_requires_review_and_proposes_no_end_without_exception(): void
    {
        $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), null, [
            TrialReviewSignal::VerifiedDeviceReuse,
        ]);

        self::assertSame(TrialReviewDisposition::VerifiedDeviceReuse, $review->disposition);
        self::assertNull($review->proposedTrialEndsAt);
        self::assertNull($review->exceptionAuditReference);
    }

    public function test_authorized_scoped_exception_is_a_distinct_review_not_a_trial(): void
    {
        $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), null, [
            TrialReviewSignal::VerifiedDeviceReuse,
        ], $this->exception());

        self::assertSame(TrialReviewDisposition::AuthorizedExceptionReview, $review->disposition);
        self::assertSame(self::AUDIT, $review->exceptionAuditReference);
        self::assertNull($review->existingTrialEndsAt);
        self::assertNotNull($review->proposedTrialEndsAt);
    }

    public function test_same_pharmacy_can_never_restart_even_after_expiry_and_with_approved_exception(): void
    {
        $ended = new DateTimeImmutable('2026-11-20T12:00:00Z');
        $prior = new RecordedPharmacyTrial(self::PHARMACY, new DateTimeImmutable('2026-11-12T12:00:00Z'), $ended);
        $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), $prior, [
            TrialReviewSignal::VerifiedDeviceReuse,
        ], $this->exception());

        self::assertSame(TrialReviewDisposition::ExistingPharmacyTrial, $review->disposition);
        self::assertSame($ended, $review->existingTrialEndsAt);
        self::assertNull($review->proposedTrialEndsAt);
        self::assertNull($review->exceptionAuditReference);
    }

    public function test_missing_historical_end_uses_only_original_start(): void
    {
        $prior = new RecordedPharmacyTrial(self::PHARMACY, new DateTimeImmutable('2026-11-12T12:00:00Z'), null);
        $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), $prior);

        self::assertSame(TrialReviewDisposition::ExistingPharmacyTrial, $review->disposition);
        self::assertSame('2026-11-19T12:00:00+00:00', $review->existingTrialEndsAt->format(DATE_ATOM));
        self::assertNull($review->proposedTrialEndsAt);
    }

    public function test_mismatched_attempt_or_pharmacy_exception_does_not_authorize_review(): void
    {
        foreach ([$this->exception(attempt: self::AUDIT), $this->exception(pharmacy: self::AUDIT)] as $exception) {
            $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), null, [
                TrialReviewSignal::VerifiedDeviceReuse,
            ], $exception);
            self::assertSame(TrialReviewDisposition::VerifiedDeviceReuse, $review->disposition);
            self::assertNull($review->exceptionAuditReference);
        }
    }

    public function test_exception_at_exact_expiry_is_not_active(): void
    {
        $review = TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), null, [
            TrialReviewSignal::VerifiedDeviceReuse,
        ], new TrialReviewException(self::PHARMACY, self::ATTEMPT, self::AUDIT, $this->now()->modify('-1 hour'), $this->now()));

        self::assertSame(TrialReviewDisposition::VerifiedDeviceReuse, $review->disposition);
    }

    public function test_mismatched_durable_record_never_becomes_a_new_candidate(): void
    {
        $prior = new RecordedPharmacyTrial(self::AUDIT, new DateTimeImmutable('2026-11-12T12:00:00Z'), null);

        $this->expectException(InvalidArgumentException::class);
        TrialEligibilityReview::evaluate(self::PHARMACY, self::ATTEMPT, $this->now(), $prior);
    }

    public function test_exception_lifetime_is_bounded(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new TrialReviewException(self::PHARMACY, self::ATTEMPT, self::AUDIT, $this->now(), $this->now()->modify('+25 hours'));
    }

    private function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-05T13:05:00Z');
    }

    private function exception(string $attempt = self::ATTEMPT, string $pharmacy = self::PHARMACY): TrialReviewException
    {
        return new TrialReviewException($pharmacy, $attempt, self::AUDIT, $this->now()->modify('-1 hour'), $this->now()->modify('+1 hour'));
    }
}
