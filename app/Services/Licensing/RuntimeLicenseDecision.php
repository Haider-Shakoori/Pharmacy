<?php

namespace App\Services\Licensing;

enum RuntimeLicenseDecision
{
    case Allow;
    case Deny;
    case DelegateLegacy;
}
