<?php

namespace App\Services\Licensing;

/** Presentation data only; these values do not authorize or block work. */
final readonly class RenewalReminder
{
    public function __construct(
        public ?RenewalReminderMilestone $milestone,
        public ?int $remainingSeconds,
        public ?int $elapsedPercent,
    ) {}
}
