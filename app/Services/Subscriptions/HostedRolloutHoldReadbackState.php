<?php

namespace App\Services\Subscriptions;

enum HostedRolloutHoldReadbackState
{
    case NeitherRecorded;
    case CentralOnly;
    case BothRecorded;
    case Conflict;
}
