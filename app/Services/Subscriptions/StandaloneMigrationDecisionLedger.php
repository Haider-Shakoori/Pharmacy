<?php

namespace App\Services\Subscriptions;

use App\Services\Licensing\DevicePublicKey;
use App\Services\Licensing\PublishedLicenseEntitlement;
use App\Services\Licensing\StandaloneV2Enrollment;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;

/** Internal review ledger; no operational data, transfer or cutover authority. */
final readonly class StandaloneMigrationDecisionLedger
{
    public const TABLE = 'standalone_migration_decisions';

    public function __construct(
        private ReleasedPolicyExecutionScope $scope,
        private EntitlementResolver $resolver,
        private StandaloneMigrationConsentVerifier $verifier,
    ) {}

    public function issue(Connection $central, PublishedLicenseEntitlement $active, array $claims,
        DevicePublicKey $key, string $database, string $backup, string $source, int $now): array
    {
        [$prior, $proposed, $binding] = $this->context($central, $active, $claims, $key, $database, $backup, $source);
        $challenge = bin2hex(random_bytes(32));
        $expiry = min($now + 600, $claims['expires_at'], $active->subscriptionExpiresAt);
        if ($expiry <= $now) {
            throw $this->denied();
        }
        // The enclosing released authority locks the subscription and activation.
        // An older outstanding challenge cannot be redeemed after a new review.
        $central->table(self::TABLE)->where('activation_id', $claims['activation_id'])
            ->whereNull('consumed_at_epoch')->whereNull('superseded_at_epoch')
            ->update(['superseded_at_epoch' => $now]);
        $central->table(self::TABLE)->insert([
            ...$binding,
            'challenge_hash' => hash('sha256', $challenge),
            'issued_at_epoch' => $now,
            'expires_at_epoch' => $expiry,
        ]);

        return [
            'challenge_id' => $challenge,
            'scope_digest' => $binding['scope_digest'],
            'source_digest' => $source,
            'current' => $prior->reviewedPolicy()->toArray(),
            'proposed' => $proposed->toArray(),
            'expires_at' => $expiry,
            'transfer_authorized' => false,
            'publication_authorized' => false,
        ];
    }

    public function decide(Connection $central, PublishedLicenseEntitlement $active, array $claims,
        DevicePublicKey $key, string $database, string $backup, string $source, string $challenge,
        bool $consent, string $payload, string $signature, int $now): array
    {
        [, , $binding] = $this->context($central, $active, $claims, $key, $database, $backup, $source);
        if (preg_match('/\A[0-9a-f]{64}\z/', $challenge) !== 1) {
            throw $this->denied();
        }
        $query = $central->table(self::TABLE)->where('challenge_hash', hash('sha256', $challenge));
        $row = (clone $query)->lockForUpdate()->first();
        if ($row === null || $row->consumed_at_epoch !== null || $row->superseded_at_epoch !== null) {
            throw $this->denied();
        }
        foreach ($binding as $field => $value) {
            if ((string) $row->{$field} !== (string) $value) {
                throw $this->denied();
            }
        }
        if (! $this->verifier->matches($key, $active->tenantId, $active->subscriptionId,
            $active->publishedVersion, $claims['activation_id'], $claims['device_id'], $database,
            $backup, $binding['scope_digest'], $source, $challenge, $consent,
            (int) $row->issued_at_epoch, (int) $row->expires_at_epoch, $now, $payload, $signature)) {
            throw $this->denied();
        }
        $receipt = hash('sha256', $payload."\0".$signature);
        if ($query->whereNull('consumed_at_epoch')->whereNull('superseded_at_epoch')
            ->where('expires_at_epoch', '>', $now)->update([
                'consumed_at_epoch' => $now, 'consented' => $consent, 'receipt_digest' => $receipt,
            ]) !== 1) {
            throw $this->denied();
        }

        return [
            'decision_status' => $consent ? 'device_asserted_consent' : 'device_asserted_withdrawal',
            'receipt_digest' => $receipt,
            'scope_digest' => $binding['scope_digest'],
            'transfer_authorized' => false,
            'publication_authorized' => false,
        ];
    }

    private function context(Connection $central, PublishedLicenseEntitlement $active, array $claims,
        DevicePublicKey $key, string $database, string $backup, string $source): array
    {
        $local = DB::connection('tenant');
        $prior = $this->scope->currentPublication($central, $local, $active->tenantId, $active->subscriptionId);
        if (config('edition_transition_evidence.standalone_consent_enabled') !== true ||
            $central->getName() !== 'central' || $prior === null || $prior->revision !== $active->publishedVersion
            || $active->policy->toArray()['edition'] !== 'desktop_only'
            || $active->policy->toArray()['desktop_cloud_sync'] !== false
            || $key->algorithm !== DevicePublicKey::ECDSA_P256
            || preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/', $database) !== 1) {
            throw $this->denied();
        }
        foreach ([$backup, $source] as $digest) {
            if (preg_match('/\A[0-9a-f]{64}\z/', $digest) !== 1) {
                throw $this->denied();
            }
        }
        $enrollment = $central->table(StandaloneV2Enrollment::TABLE)
            ->where('activation_id', $claims['activation_id'])->lockForUpdate()->first();
        $enrollmentScope = hash('sha256', json_encode([
            $claims['tenant_id'], $claims['subscription_id'], $claims['license_id'],
            $claims['license_version'], $claims['entitlement_version'], $claims['activation_id'],
            $claims['device_id'], $claims['device_key_fingerprint'], $claims['offline_allocation']['id'] ?? null,
        ], JSON_THROW_ON_ERROR));
        if ($enrollment === null || $enrollment->database_id !== $database
            || $enrollment->confirmed_at_epoch === null || ! hash_equals($enrollment->scope_sha256, $enrollmentScope)) {
            throw $this->denied();
        }
        $stored = $central->table('subscriptions')->where('id', $active->subscriptionId)
            ->lockForUpdate()->value('entitlement_snapshot');
        $proposed = $this->resolver->resolveSubscription($stored);
        if ($proposed === null || $proposed->toArray()['entitlement_version'] !== $prior->revision + 1
            || ! (new EntitlementChangePreview)->inspect($active->policy, $proposed)->requiresDataMigrationReview) {
            throw $this->denied();
        }

        return [$prior, $proposed, [
            'tenant_id' => $active->tenantId,
            'subscription_id' => $active->subscriptionId,
            'activation_id' => $claims['activation_id'],
            'device_id' => $claims['device_id'],
            'database_id' => $database,
            'license_version' => $active->licenseVersion,
            'prior_revision' => $active->publishedVersion,
            'key_fingerprint' => $key->fingerprint,
            'backup_digest' => $backup,
            'source_digest' => $source,
            'scope_digest' => EditionTransitionEvidence::digest($prior, $proposed, $source),
        ]];
    }

    private function denied(): AuthenticationException
    {
        return new AuthenticationException('The standalone transition review is not authorized.');
    }
}
