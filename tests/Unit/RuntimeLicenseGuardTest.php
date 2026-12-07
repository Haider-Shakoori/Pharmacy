<?php

namespace Tests\Unit;

use App\Enums\LicenseStatus;
use App\Enums\SubscriptionStatus;
use App\Services\Licensing\RuntimeLicenseAction;
use App\Services\Licensing\RuntimeLicenseDecision;
use App\Services\Licensing\RuntimeLicenseEvidence;
use App\Services\Licensing\RuntimeLicenseGuard;
use App\Services\Licensing\RuntimeLicenseState;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class RuntimeLicenseGuardTest extends TestCase
{
    #[DataProvider('classificationCases')]
    public function test_classification_order_and_exact_boundaries(
        RuntimeLicenseEvidence $evidence,
        ?DateTimeImmutable $trustedNow,
        RuntimeLicenseState $expected,
    ): void {
        self::assertSame($expected, (new RuntimeLicenseGuard)->classify($evidence, $trustedNow));
    }

    public static function classificationCases(): iterable
    {
        $now = self::time('2027-01-01T00:00:00Z');
        $before = self::time('2026-12-31T23:59:59.999999Z');
        $later = self::time('2027-01-02T00:00:00Z');
        $trial = RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Trial, $now, $later);
        $paid = RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Active, $later, $now);

        yield 'valid until exact expiration' => [$trial, $before, RuntimeLicenseState::Valid];
        yield 'subscription deadline limits later lease' => [$trial, $now, RuntimeLicenseState::ExpiredReadOnly];
        yield 'lease exact deadline requires verification before contract expires' => [$paid, $now, RuntimeLicenseState::VerificationRequired];
        yield 'shorter lease does not hide authenticated known expiry' => [$paid, $later, RuntimeLicenseState::ExpiredReadOnly];
        yield 'no trustworthy time' => [$paid, null, RuntimeLicenseState::VerificationRequired];
        yield 'server revoked outranks suspended without trusted time' => [
            RuntimeLicenseEvidence::verified(LicenseStatus::Revoked, SubscriptionStatus::Suspended, null, null),
            null,
            RuntimeLicenseState::Revoked,
        ];
        yield 'server suspended outranks earlier local expiry' => [
            RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Suspended, $before, $before),
            $now,
            RuntimeLicenseState::Suspended,
        ];
        yield 'explicit verified expired status permits read-only classification without changing local time' => [
            RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Expired, null, null),
            null,
            RuntimeLicenseState::ExpiredReadOnly,
        ];
        yield 'cancelled' => [
            RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Cancelled, $later, $later),
            $now,
            RuntimeLicenseState::Cancelled,
        ];
        yield 'pending does not activate' => [
            RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Pending, $later, $later),
            $now,
            RuntimeLicenseState::VerificationRequired,
        ];
        yield 'missing lease' => [
            RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Active, $later, null),
            $now,
            RuntimeLicenseState::VerificationRequired,
        ];
        yield 'missing authoritative subscription date' => [
            RuntimeLicenseEvidence::verified(LicenseStatus::Active, SubscriptionStatus::Active, null, $later),
            $now,
            RuntimeLicenseState::VerificationRequired,
        ];
        yield 'verification absence never uses legacy' => [
            RuntimeLicenseEvidence::verificationRequired(), $now, RuntimeLicenseState::VerificationRequired,
        ];
        yield 'tamper never uses legacy' => [RuntimeLicenseEvidence::tamperDetected(), $now, RuntimeLicenseState::TamperDetected];
        yield 'explicit legacy only' => [RuntimeLicenseEvidence::confirmedLegacy(), $now, RuntimeLicenseState::Legacy];
    }

    #[DataProvider('authorizationCases')]
    public function test_action_requires_authentication_role_and_eligible_license_state(
        RuntimeLicenseState $state,
        RuntimeLicenseAction $action,
        bool $authenticated,
        bool $permitted,
        RuntimeLicenseDecision $expected,
    ): void {
        self::assertSame($expected, (new RuntimeLicenseGuard)->decide($state, $action, $authenticated, $permitted));
    }

    public static function authorizationCases(): iterable
    {
        yield 'valid and permitted write' => [RuntimeLicenseState::Valid, RuntimeLicenseAction::OperationalWrite, true, true, RuntimeLicenseDecision::Allow];
        yield 'anonymous cannot see history' => [RuntimeLicenseState::ExpiredReadOnly, RuntimeLicenseAction::ViewHistory, false, true, RuntimeLicenseDecision::Deny];
        yield 'role required for reports' => [RuntimeLicenseState::ExpiredReadOnly, RuntimeLicenseAction::ViewReports, true, false, RuntimeLicenseDecision::Deny];
        yield 'expired writes blocked' => [RuntimeLicenseState::ExpiredReadOnly, RuntimeLicenseAction::OperationalWrite, true, true, RuntimeLicenseDecision::Deny];
        yield 'verification required denies write' => [RuntimeLicenseState::VerificationRequired, RuntimeLicenseAction::OperationalWrite, true, true, RuntimeLicenseDecision::Deny];
        yield 'verification required allows scoped recovery' => [RuntimeLicenseState::VerificationRequired, RuntimeLicenseAction::VerifyOrRecover, true, true, RuntimeLicenseDecision::Allow];
        yield 'legacy is delegation not grant' => [RuntimeLicenseState::Legacy, RuntimeLicenseAction::ViewHistory, true, true, RuntimeLicenseDecision::DelegateLegacy];

        foreach ([
            RuntimeLicenseAction::ViewHistory, RuntimeLicenseAction::ViewReports,
            RuntimeLicenseAction::ViewInventory, RuntimeLicenseAction::PrintExistingInvoice,
            RuntimeLicenseAction::ExportOwnRecords, RuntimeLicenseAction::LocalBackup,
            RuntimeLicenseAction::RenewSubscription,
        ] as $action) {
            yield 'expired permits '.$action->name => [RuntimeLicenseState::ExpiredReadOnly, $action, true, true, RuntimeLicenseDecision::Allow];
        }

        foreach ([
            RuntimeLicenseState::Suspended, RuntimeLicenseState::Revoked, RuntimeLicenseState::Cancelled,
            RuntimeLicenseState::TamperDetected, RuntimeLicenseState::VerificationRequired,
        ] as $state) {
            yield 'history denied '.$state->name => [$state, RuntimeLicenseAction::ViewHistory, true, true, RuntimeLicenseDecision::Deny];
        }
    }

    private static function time(string $value): DateTimeImmutable
    {
        return new DateTimeImmutable($value);
    }
}
