<?php

namespace App\Services\Licensing;

enum ChannelPolicyDecision
{
    case Allow;
    case Deny;
    case DelegateLegacy;
}
