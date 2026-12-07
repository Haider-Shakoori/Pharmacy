<?php

namespace App\Services\Licensing;

use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Encryption\Encrypter;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Facades\Date;
use LogicException;

/**
 * Non-routed enrollment component. The authority must confirm initial enrollment
 * for this exact activation and return its CURRENT approved publication while
 * locking the relevant authority rows on the supplied central connection.
 */
final readonly class StandaloneAdminGrantLedger
{
    public const TABLE = 'standalone_admin_grant_issuances';

    public function __construct(
        private DatabaseManager $database,
        private StandaloneAdminGrantIssuer $issuer,
        private SignedTokenVerifier $tokens,
        private OfflineLeaseSigner $signer,
        private Encrypter $encrypter,
    ) {}

    public function issueOrReplay(string $lease, string $activation, string $device, Closure $authorizeInitialEnrollment): string
    {
        PublishedLicenseEntitlement::requireIdentity($activation);
        PublishedLicenseEntitlement::requireIdentity($device);
        $db = $this->database->connection('central');
        if ($db->getName() !== 'central' || $db->transactionLevel() !== 0) {
            throw new LogicException('Standalone enrollment requires a fresh central transaction.');
        }

        return $db->transaction(function () use ($db, $lease, $activation, $device, $authorizeInitialEnrollment): string {
            // The authority reads and locks tenant, subscription, license, then
            // the approved publication in its established order, on this connection.
            $active = $authorizeInitialEnrollment($db, $activation, $device);
            if (! $active instanceof PublishedLicenseEntitlement) {
                throw $this->reject();
            }

            $binding = $db->table('license_activations')->where('id', $activation)
                ->where('license_id', $active->licenseId)->lockForUpdate()
                ->first(['id', 'license_id', 'device_id', 'platform', 'revoked_at']);
            if ($binding === null || $binding->id !== $activation || $binding->license_id !== $active->licenseId
                || $binding->device_id !== $device || $binding->platform !== 'windows' || $binding->revoked_at !== null) {
                throw $this->reject();
            }

            $now = Date::now()->getTimestamp();
            // This does not sign a new grant. Even exact retries must still be
            // authorized under the current publication and exact unexpired lease.
            $claims = $this->issuer->claimsFor($active, $lease, $activation, $device, $now);
            $scope = hash('sha256', json_encode([
                $active->tenantId, $active->subscriptionId, $active->licenseId, $active->licenseVersion,
                $active->publishedVersion, $active->publishedAt, $active->status->value, $active->subscriptionExpiresAt,
                $activation, $device, $claims['lease_sha256'],
            ], JSON_THROW_ON_ERROR));
            $record = $db->table(self::TABLE)->where('activation_id', $activation)->lockForUpdate()->first();
            if ($record !== null) {
                if ($record->activation_id !== $activation || ! hash_equals($record->scope_sha256, $scope)
                    || (int) $record->expires_at_epoch <= $now) {
                    throw $this->reject();
                }

                $proof = $this->encrypter->decrypt($record->encrypted_proof, false);
                if (! is_string($proof)) {
                    throw $this->reject();
                }
                $stored = $this->tokens->verify($proof, purpose: StandaloneAdminGrantIssuer::PURPOSE);
                $expected = array_replace($claims, [
                    'grant_id' => $record->grant_id,
                    'issued_at' => (int) $record->issued_at_epoch,
                    'expires_at' => (int) $record->expires_at_epoch,
                ]);
                if ($stored !== $expected || $stored['issued_at'] > $now || $stored['expires_at'] > $claims['expires_at']) {
                    throw $this->reject();
                }

                return $proof;
            }

            $proof = $this->signer->sign($claims);
            $db->table(self::TABLE)->insert([
                'activation_id' => $activation,
                'grant_id' => $claims['grant_id'],
                'scope_sha256' => $scope,
                'issued_at_epoch' => $claims['issued_at'],
                'expires_at_epoch' => $claims['expires_at'],
                'encrypted_proof' => $this->encrypter->encrypt($proof, false),
            ]);

            return $proof;
        });
    }

    private function reject(): AuthenticationException
    {
        return new AuthenticationException('Initial standalone administrator setup is not authorized.');
    }
}
