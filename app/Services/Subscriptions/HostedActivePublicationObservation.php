<?php

namespace App\Services\Subscriptions;

/**
 * A read-only observation across two stores, not a grant or a legacy decision.
 */
final readonly class HostedActivePublicationObservation
{
    private function __construct(
        public HostedPublicationObservationStatus $status,
        public ?EntitlementPolicy $policy = null,
        public ?int $revision = null,
        public ?string $digest = null,
    ) {}

    public static function missing(): self
    {
        return new self(HostedPublicationObservationStatus::NoConfirmedPublication);
    }

    public static function awaitingCorroboration(): self
    {
        return new self(HostedPublicationObservationStatus::AwaitingCorroboration);
    }

    public static function corroborated(EntitlementPolicy $policy, int $revision, string $digest): self
    {
        return new self(HostedPublicationObservationStatus::ConfirmedObservation, $policy, $revision, $digest);
    }
}
