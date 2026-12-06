<?php

namespace App\Services\Mobile;

use RuntimeException;

/** Propagate rejected events out of the transaction before returning a response. */
final class RejectedReleasedSyncEvent extends RuntimeException
{
    public function __construct(public readonly array $result)
    {
        parent::__construct('The synchronization event was rejected.');
    }
}
