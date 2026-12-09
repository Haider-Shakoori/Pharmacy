<?php

namespace App\Services\Subscriptions;

use Illuminate\Database\Connection;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use LogicException;

final class DurableTrialHistory
{
    public const SECONDS = 604800;

    public function used(Connection $db, string $tenant): bool
    {
        return $db->table('license_trial_history')->where('tenant_id', $tenant)->lockForUpdate()->first() !== null;
    }

    public function record(Connection $db, string $tenant, string $subscription, int $start): void
    {
        $db->table('license_trial_history')->insert([
            'tenant_id' => $tenant, 'subscription_id' => $subscription,
            'started_epoch' => $start, 'ends_epoch' => $start + self::SECONDS,
        ]);
    }

    // Called only under the authority transaction. Device material must come
    // from a successfully verified proof, never a client-supplied device UUID.
    public function allowEvidence(Connection $db, string $tenant, string $kind, string $material, int $now): bool
    {
        if ($db->transactionLevel() < 1 || ! in_array($kind, ['registration_alias', 'verified_device_reuse'], true)
            || $material === '') {
            throw new LogicException('Trial evidence requires a trusted transaction and subject.');
        }

        $digest = hash('sha256', "darmaltoon.trial.{$kind}.v1\0".$material);
        $evidence = $db->table('license_trial_evidence')->where('kind', $kind)->where('digest', $digest);
        $db->table('license_trial_evidence')->insertOrIgnore([
            'kind' => $kind, 'digest' => $digest, 'first_tenant_id' => $tenant,
        ]);
        $owner = $evidence->lockForUpdate()->first();
        if ($owner === null) {
            throw new LogicException('Trial evidence reservation failed.');
        }
        if ($owner->first_tenant_id === $tenant || ! config('license_trial_review.enabled', false)) {
            return true;
        }

        $query = $db->table('license_trial_reviews')->where('tenant_id', $tenant)->where('kind', $kind)->where('digest', $digest);
        $review = $query->lockForUpdate()->first();
        if ($review === null) {
            $id = (string) Str::ulid();
            $db->table('license_trial_reviews')->insert([
                'id' => $id, 'tenant_id' => $tenant, 'kind' => $kind, 'digest' => $digest,
                'status' => 'pending', 'created_epoch' => $now,
            ]);
            $this->audit($db, $id, null, 'requested', $kind, $now);

            return false;
        }
        if ($review->status === 'consumed') {
            // A confirmed exception stays scoped to this same evidence and
            // tenant; durable history still forbids restarting its trial.
            return true;
        }
        if ($review->status === 'approved' && (int) $review->approved_until > $now) {
            $query->update(['status' => 'consumed']);
            $this->audit($db, $review->id, null, 'consumed', 'authorized_exception', $now);

            return true;
        }
        if ($review->status === 'approved') {
            $query->update(['status' => 'pending', 'approved_until' => null]);
            $this->audit($db, $review->id, null, 'expired', 'approval_expired', $now);
        }

        return false;
    }

    public function decide(Connection $db, string $id, string $actor, string $decision, string $reason, int $now): void
    {
        if (! in_array($decision, ['approved', 'rejected'], true)
            || ! in_array($reason, ['verified_distinct_pharmacy', 'verified_device_transfer', 'insufficient_evidence'], true)
            || ($decision === 'approved' && $reason === 'insufficient_evidence')
            || ($decision === 'rejected' && $reason !== 'insufficient_evidence')) {
            throw ValidationException::withMessages(['decision' => 'Invalid review decision or reason.']);
        }
        $db->transaction(function () use ($db, $id, $actor, $decision, $reason, $now): void {
            $query = $db->table('license_trial_reviews')->where('id', $id);
            $review = $query->lockForUpdate()->first();
            if ($review === null || ! in_array($review->status, ['pending', 'rejected'], true)) {
                throw ValidationException::withMessages(['decision' => 'This review cannot be decided again.']);
            }
            $query->update(['status' => $decision, 'approved_until' => $decision === 'approved' ? $now + 86400 : null]);
            $this->audit($db, $id, $actor, $decision, $reason, $now);
        });
    }

    private function audit(Connection $db, string $review, ?string $actor, string $action, string $reason, int $now): void
    {
        $db->table('license_trial_review_audits')->insert([
            'id' => (string) Str::ulid(), 'review_id' => $review, 'actor_id' => $actor,
            'action' => $action, 'reason' => $reason, 'recorded_epoch' => $now,
        ]);
    }
}
