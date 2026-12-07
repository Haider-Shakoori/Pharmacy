<?php

namespace App\Services\Subscriptions;

use RuntimeException;

final class TenantQuotaCapacityExceeded extends RuntimeException
{
    public function __construct(
        public readonly TenantQuotaResource $resource,
        public readonly int $limit,
    ) {
        parent::__construct('The active '.$resource->value.' allowance has been reached.');
    }
}
