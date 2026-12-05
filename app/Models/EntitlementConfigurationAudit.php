<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;
use Stancl\Tenancy\Database\Concerns\CentralConnection;

#[Fillable([
    'platform_admin_id',
    'target_type',
    'target_id',
    'previous_revision',
    'new_revision',
    'previous_edition',
    'new_edition',
    'reason',
    'changed_fields',
])]
class EntitlementConfigurationAudit extends Model
{
    use CentralConnection, HasUlids;

    protected function casts(): array
    {
        return [
            'previous_revision' => 'integer',
            'new_revision' => 'integer',
            'changed_fields' => 'array',
        ];
    }
}
