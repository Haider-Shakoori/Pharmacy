<?php

namespace App\Services\Subscriptions;

use App\Models\PlatformAdmin;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Auth\SessionGuard;
use Illuminate\Contracts\Auth\Factory as AuthFactory;
use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

/**
 * Server-only, append-only evidence register for a separately reviewed migration.
 * An administrator's recorded attestation is not a customer signature, a
 * verified artifact by itself, or permission to upload or activate data.
 */
final readonly class EditionTransitionEvidence
{
    public const TABLE = 'edition_transition_evidence';

    public const KINDS = ['customer_consent', ...EntitlementChangePreview::MIGRATION_GATES];

    private const MAX_AGE_SECONDS = 86400;

    public function __construct(
        private AuthFactory $auth,
        private ReleasedPolicyExecutionScope $scope,
        private EntitlementResolver $resolver,
    ) {}

    public static function digest(HostedEntitlementPublication $prior, EntitlementPolicy $proposed, string $sourceManifestDigest): string
    {
        self::assertHash($sourceManifestDigest);
        if ($proposed->toArray()['entitlement_version'] !== $prior->revision + 1) {
            throw new InvalidArgumentException('The edition transition must advance the exact released revision.');
        }

        return hash('sha256', json_encode([
            'schema' => 'darmaltoon.edition-transition.v1',
            'tenant_id' => $prior->tenantId,
            'subscription_id' => $prior->subscriptionId,
            'prior_digest' => $prior->digest,
            'proposed_policy' => $proposed->toArray(),
            'source_manifest_digest' => $sourceManifestDigest,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
    }

    /**
     * Record the reference and hash of separately verified evidence; never
     * accept a checkbox or raw customer data as proof. No HTTP route is
     * registered until a trusted evidence acquisition adapter is available.
     */
    public function recordLocked(
        HostedEntitlementPublication $prior,
        EntitlementPolicy $proposed,
        Connection $central,
        Connection $tenant,
        string $sourceManifestDigest,
        string $kind,
        string $artifactDigest,
        string $evidenceReference,
        bool $passed,
    ): string {
        $actor = $this->authorize();
        $digest = $this->assertScope($prior, $proposed, $central, $tenant, $sourceManifestDigest);
        self::assertHash($artifactDigest);
        if (! in_array($kind, self::KINDS, true) || ! Str::isUlid($evidenceReference)) {
            throw new InvalidArgumentException('Invalid migration evidence reference or kind.');
        }

        $admin = $central->table('platform_admins')->where('id', $actor)->lockForUpdate()->first();
        if ($admin === null || ! in_array($admin->is_active, [true, 1, '1'], true)) {
            throw new AuthorizationException('An active platform administrator is required.');
        }

        $now = time();
        $id = (string) Str::ulid();
        $central->table(self::TABLE)->insert([
            'id' => $id,
            'tenant_id' => $prior->tenantId,
            'subscription_id' => $prior->subscriptionId,
            'prior_revision' => $prior->revision,
            'proposed_revision' => $prior->revision + 1,
            'scope_digest' => $digest,
            'source_manifest_digest' => $sourceManifestDigest,
            'kind' => $kind,
            'artifact_digest' => $artifactDigest,
            'evidence_reference' => $evidenceReference,
            'recorded_by' => $actor,
            'passed' => $passed,
            'recorded_at_epoch' => $now,
            'expires_at_epoch' => $now + self::MAX_AGE_SECONDS,
        ]);

        return $id;
    }

    /** Sanitized administrative observations only; never operational authority. */
    public function reviewLocked(
        HostedEntitlementPublication $prior,
        EntitlementPolicy $proposed,
        Connection $central,
        Connection $tenant,
        string $sourceManifestDigest,
    ): array {
        $this->authorize();
        $digest = $this->assertScope($prior, $proposed, $central, $tenant, $sourceManifestDigest);
        $now = time();
        $rows = $central->table(self::TABLE)
            ->where('tenant_id', $prior->tenantId)->where('subscription_id', $prior->subscriptionId)
            ->where('prior_revision', $prior->revision)->where('proposed_revision', $prior->revision + 1)
            ->where('scope_digest', $digest)->where('source_manifest_digest', $sourceManifestDigest)
            ->orderByDesc('recorded_at_epoch')->orderByDesc('id')->lockForUpdate()->get();
        $status = [];
        foreach (self::KINDS as $kind) {
            $row = $rows->firstWhere('kind', $kind);
            $status[$kind] = $row === null ? 'missing' : (
                (int) $row->recorded_at_epoch > $now || (int) $row->expires_at_epoch <= $now
                || (int) $row->expires_at_epoch - (int) $row->recorded_at_epoch !== self::MAX_AGE_SECONDS
                    ? 'expired' : (in_array($row->passed, [true, 1, '1'], true) ? 'attested' : 'failed')
            );
        }

        return $status;
    }

    private function assertScope(
        HostedEntitlementPublication $prior,
        EntitlementPolicy $proposed,
        Connection $central,
        Connection $tenant,
        string $sourceManifestDigest,
    ): string {
        if ($this->scope->currentPublication($central, $tenant, $prior->tenantId, $prior->subscriptionId) !== $prior
            || ! $central->getSchemaBuilder()->hasTable(self::TABLE)) {
            throw new LogicException('Transition evidence requires the current locked subscription scope.');
        }
        $stored = $central->table('subscriptions')->where('id', $prior->subscriptionId)
            ->lockForUpdate()->value('entitlement_snapshot');
        if ($this->resolver->resolveSubscription($stored)?->toArray() !== $proposed->toArray()) {
            throw new LogicException('The staged transition no longer matches the evidence scope.');
        }

        return self::digest($prior, $proposed, $sourceManifestDigest);
    }

    private function authorize(): string
    {
        $guard = $this->auth->guard('platform');
        $actor = $guard instanceof SessionGuard ? $guard->user() : null;
        if (config('edition_transition_evidence.enabled') !== true || ! $actor instanceof PlatformAdmin
            || ! $actor->is_active || $guard->viaRemember()
            || ! in_array((string) $actor->getKey(), (array) config('edition_transition_evidence.admin_ids', []), true)) {
            throw new AuthorizationException('Edition transition evidence is not authorized.');
        }

        return (string) $actor->getKey();
    }

    private static function assertHash(string $digest): void
    {
        if (preg_match('/\\A[0-9a-f]{64}\\z/', $digest) !== 1) {
            throw new InvalidArgumentException('A canonical SHA-256 evidence digest is required.');
        }
    }
}
