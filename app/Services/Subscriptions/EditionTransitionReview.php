<?php

namespace App\Services\Subscriptions;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use LogicException;

/**
 * Read-only review of exact-scope customer decisions and administrative
 * attestations. Never promotes an attestation to independently verified proof.
 */
final readonly class EditionTransitionReview
{
    public function __construct(
        private EditionTransitionEvidence $ledger,
        private ReleasedPolicyExecutionScope $scope,
    ) {}

    public function inspectLocked(
        HostedEntitlementPublication $prior,
        EntitlementPolicy $proposed,
        Connection $central,
        Connection $tenant,
        string $manifest,
    ): array {
        if ($this->scope->currentPublication($central, $tenant, $prior->tenantId, $prior->subscriptionId) !== $prior) {
            throw new LogicException('Edition review requires the exact released scope.');
        }
        // The ledger independently checks platform authorization and staged policy.
        $attestations = $this->ledger->reviewLocked($prior, $proposed, $central, $tenant, $manifest);
        $digest = EditionTransitionEvidence::digest($prior, $proposed, $manifest);
        $status = 'unavailable';
        if (($prior->reviewedPolicy()->toArray()['web'] || $prior->reviewedPolicy()->toArray()['mobile'])
            && $central->getSchemaBuilder()->hasTable('edition_transition_customer_decisions')) {
            $decision = $central->table('edition_transition_customer_decisions')
                ->where('tenant_id', $prior->tenantId)->where('subscription_id', $prior->subscriptionId)
                ->where('prior_revision', $prior->revision)->where('proposed_revision', $prior->revision + 1)
                ->where('scope_digest', $digest)->where('source_manifest_digest', $manifest)
                ->orderByDesc('sequence')->lockForUpdate()->first();
            $status = 'missing';
            if ($decision !== null) {
                $business = $central->table('businesses')->where('tenant_id', $prior->tenantId)->lockForUpdate()->first();
                $owner = $tenant->table('users')->where('id', $decision->owner_user_id)->lockForUpdate()->first();
                $validOwner = $business !== null && $owner !== null && in_array($owner->is_active, [true, 1, '1'], true)
                    && is_string($business->owner_email) && $business->owner_email !== ''
                    && Str::lower((string) $owner->email) === Str::lower($business->owner_email)
                    && $tenant->table('role_user')->join('roles', 'roles.id', '=', 'role_user.role_id')
                        ->where('role_user.user_id', $owner->id)->where('roles.code', 'owner')
                        ->where('roles.is_system', true)->exists();
                $now = time();
                $status = match (true) {
                    ! in_array($decision->consented, [true, 1, '1'], true) => 'withdrawn',
                    ! $validOwner, (int) $decision->recorded_at_epoch > $now,
                    (int) $decision->expires_at_epoch <= $now,
                    (int) $decision->expires_at_epoch - (int) $decision->recorded_at_epoch !== 86400 => 'expired',
                    default => 'consented',
                };
            }
        }

        $standalone = ['consented' => 0, 'withdrawn' => 0, 'expired_or_invalid' => 0];
        if ($prior->reviewedPolicy()->toArray()['edition'] === 'desktop_only'
            && $central->getSchemaBuilder()->hasTable(StandaloneMigrationDecisionLedger::TABLE)) {
            $rows = $central->table(StandaloneMigrationDecisionLedger::TABLE)
                ->where('tenant_id', $prior->tenantId)->where('subscription_id', $prior->subscriptionId)
                ->where('prior_revision', $prior->revision)->where('scope_digest', $digest)
                ->where('source_digest', $manifest)->whereNotNull('consumed_at_epoch')
                ->orderByDesc('sequence')->lockForUpdate()->get()->unique('activation_id');
            foreach ($rows as $row) {
                $activation = $central->table('license_activations as a')->join('licenses as l', 'l.id', '=', 'a.license_id')
                    ->where('a.id', $row->activation_id)->where('l.subscription_id', $prior->subscriptionId)
                    ->where('l.version', $row->license_version)->where('a.device_id', $row->device_id)
                    ->where('a.platform', 'windows')->whereNull('a.revoked_at')->whereNull('l.revoked_at')
                    ->lockForUpdate()->first(['a.id']);
                $key = $central->table('license_device_keys')->where('activation_id', $row->activation_id)->lockForUpdate()->first();
                $enrollment = $central->table('standalone_v2_enrollments')->where('activation_id', $row->activation_id)->lockForUpdate()->first();
                $now = time();
                $valid = $activation !== null && $key !== null && $enrollment !== null
                    && hash_equals($key->fingerprint, $row->key_fingerprint)
                    && $enrollment->database_id === $row->database_id && $enrollment->confirmed_at_epoch !== null
                    && (int) $row->consumed_at_epoch <= $now && (int) $row->consumed_at_epoch + 86400 > $now
                    && is_string($row->receipt_digest);
                $bucket = ! $valid ? 'expired_or_invalid' : (in_array($row->consented, [true, 1, '1'], true) ? 'consented' : 'withdrawn');
                $standalone[$bucket]++;
            }
        }

        return [
            'standalone_device_assertions' => $standalone,
            'scope_digest' => $digest,
            'customer_decision' => $status,
            'administrative_attestations' => $attestations,
            'all_gates_independently_verified' => false,
            'transfer_authorized' => false,
            'publication_authorized' => false,
        ];
    }
}
