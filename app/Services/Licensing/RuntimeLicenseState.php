<?php

namespace App\Services\Licensing;

enum RuntimeLicenseState
{
    case Valid;
    case ExpiredReadOnly;
    case Suspended;
    case Revoked;
    case Cancelled;
    case VerificationRequired;
    case TamperDetected;
    case Legacy;
}
