<?php

namespace App\Services\Subscriptions;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class RecordedPharmacyTrial
{
    public function __construct(
        public string $pharmacyId,
        public DateTimeImmutable $startedAt,
        public ?DateTimeImmutable $recordedEndsAt,
    ) {
        if (preg_match('/\A[0-9A-HJKMNP-TV-Z]{26}\z/i', $pharmacyId) !== 1
            || $startedAt->getTimestamp() <= 0 || ($recordedEndsAt !== null && $recordedEndsAt <= $startedAt)) {
            throw new InvalidArgumentException('The existing pharmacy trial record is invalid.');
        }
    }
}
