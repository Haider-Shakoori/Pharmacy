<?php

namespace App\Services\Subscriptions;

use RuntimeException;

final class EntitlementRevisionConflict extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('This entitlement configuration has changed. Reload and review the current revision before saving.');
    }
}
