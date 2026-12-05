<?php

namespace App\Services\Licensing;

enum DeviceQuotaDecision
{
    case Legacy;
    case Allowed;
    case ChannelDisabled;
    case CapacityReached;
    case ReassignmentRequired;
}
