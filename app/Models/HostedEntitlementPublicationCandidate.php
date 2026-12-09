<?php

namespace App\Models;

use App\Services\Subscriptions\EntitlementPublicationState;
use Illuminate\Database\Eloquent\Model;

final class HostedEntitlementPublicationCandidate extends Model
{
    protected $connection = 'central';

    protected $keyType = 'string';

    public $incrementing = false;

    public $timestamps = false;

    /** @var array<int, string> */
    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'prior_active_revision' => 'integer',
            'revision' => 'integer',
            'state' => EntitlementPublicationState::class,
            'pending_policy' => 'array',
            'requested_at' => 'immutable_datetime',
        ];
    }
}
