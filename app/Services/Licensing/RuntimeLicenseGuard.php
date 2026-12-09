<?php

namespace App\Services\Licensing;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionStatus;
use DateTimeImmutable;

/**
 * Pure runtime decision helper; intentionally not bound to an application
 * path. The caller owns proof verification, tenant scope and role checks.
 */
final class RuntimeLicenseGuard
{
    public function classify(RuntimeLicenseEvidence $evidence, ?DateTimeImmutable $trustedNow): RuntimeLicenseState
    {
        if ($evidence->unverifiedState !== null) {
            return $evidence->unverifiedState;
        }
        if ($evidence->licenseStatus === LicenseStatus::Revoked) {
            return RuntimeLicenseState::Revoked;
        }

        // An authenticated explicit server status does not require local time.
        switch ($evidence->subscriptionStatus) {
            case SubscriptionStatus::Suspended:
                return RuntimeLicenseState::Suspended;
            case SubscriptionStatus::Cancelled:
                return RuntimeLicenseState::Cancelled;
            case SubscriptionStatus::Expired:
                return RuntimeLicenseState::ExpiredReadOnly;
            case SubscriptionStatus::Active:
            case SubscriptionStatus::Trial:
                break;
            default:
                return RuntimeLicenseState::VerificationRequired;
        }

        if ($trustedNow === null || $evidence->subscriptionExpiresAt === null) {
            return RuntimeLicenseState::VerificationRequired;
        }
        if ($trustedNow >= $evidence->subscriptionExpiresAt) {
            return RuntimeLicenseState::ExpiredReadOnly;
        }
        if ($evidence->leaseExpiresAt === null || $trustedNow >= $evidence->leaseExpiresAt) {
            return RuntimeLicenseState::VerificationRequired;
        }

        return RuntimeLicenseState::Valid;
    }

    public function decide(
        RuntimeLicenseState $state,
        RuntimeLicenseAction $action,
        bool $userAuthenticated,
        bool $hasActionPermission,
    ): RuntimeLicenseDecision {
        if (! $userAuthenticated || ! $hasActionPermission) {
            return RuntimeLicenseDecision::Deny;
        }
        if ($state === RuntimeLicenseState::Legacy) {
            return RuntimeLicenseDecision::DelegateLegacy;
        }
        if ($state === RuntimeLicenseState::Valid || $action === RuntimeLicenseAction::VerifyOrRecover) {
            return RuntimeLicenseDecision::Allow;
        }

        return match ($state) {
            RuntimeLicenseState::ExpiredReadOnly => match ($action) {
                RuntimeLicenseAction::ViewHistory,
                RuntimeLicenseAction::ViewReports,
                RuntimeLicenseAction::ViewInventory,
                RuntimeLicenseAction::PrintExistingInvoice,
                RuntimeLicenseAction::ExportOwnRecords,
                RuntimeLicenseAction::LocalBackup,
                RuntimeLicenseAction::RenewSubscription => RuntimeLicenseDecision::Allow,
                default => RuntimeLicenseDecision::Deny,
            },
            default => RuntimeLicenseDecision::Deny,
        };
    }
}
