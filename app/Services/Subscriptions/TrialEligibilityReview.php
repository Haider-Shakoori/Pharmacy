<?php

namespace App\Services\Subscriptions;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;

final readonly class TrialEligibilityReview
{
    private function __construct(
        public TrialReviewDisposition $disposition,
        public ?DateTimeImmutable $existingTrialEndsAt = null,
        public ?DateTimeImmutable $proposedTrialEndsAt = null,
        public ?string $exceptionAuditReference = null,
    ) {}

    /**
     * Review only; the result never creates a subscription, resets a trial or
     * issues a license. Inputs come from trusted server/durable state, not the
     * installer or an HTTP request.
     *
     * @param  list<TrialReviewSignal>  $serverSignals
     */
    public static function evaluate(
        string $pharmacyId,
        string $attemptId,
        DateTimeImmutable $serverNow,
        ?RecordedPharmacyTrial $priorTrial,
        array $serverSignals = [],
        ?TrialReviewException $exception = null,
    ): self {
        foreach ([$pharmacyId, $attemptId] as $id) {
            if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $id) !== 1) {
                throw new InvalidArgumentException('Trial review requires valid pharmacy and attempt identities.');
            }
        }
        if ($serverNow->getTimestamp() <= 0 || ! array_is_list($serverSignals)) {
            throw new InvalidArgumentException('Invalid server time or trial evidence.');
        }
        foreach ($serverSignals as $signal) {
            if (! $signal instanceof TrialReviewSignal) {
                throw new InvalidArgumentException('Invalid server-classified trial signal.');
            }
        }

        if ($priorTrial !== null) {
            if ($priorTrial->pharmacyId !== $pharmacyId || $priorTrial->startedAt > $serverNow) {
                throw new InvalidArgumentException('The durable trial record does not match this review.');
            }

            return new self(
                TrialReviewDisposition::ExistingPharmacyTrial,
                existingTrialEndsAt: $priorTrial->recordedEndsAt ?? self::sevenDayEnd($priorTrial->startedAt),
            );
        }

        if (in_array(TrialReviewSignal::VerifiedDeviceReuse, $serverSignals, true)) {
            if ($exception === null || ! $exception->appliesTo($pharmacyId, $attemptId, $serverNow)) {
                return new self(TrialReviewDisposition::VerifiedDeviceReuse);
            }

            return new self(
                TrialReviewDisposition::AuthorizedExceptionReview,
                proposedTrialEndsAt: self::sevenDayEnd($serverNow),
                exceptionAuditReference: $exception->auditReference,
            );
        }

        return new self(
            TrialReviewDisposition::NewReviewCandidate,
            proposedTrialEndsAt: self::sevenDayEnd($serverNow),
        );
    }

    private static function sevenDayEnd(DateTimeImmutable $instant): DateTimeImmutable
    {
        // Timezone changes/DST cannot change the length of a prospective trial.
        return $instant->setTimezone(new DateTimeZone('UTC'))->modify('+7 days');
    }
}
