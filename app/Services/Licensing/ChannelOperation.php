<?php

namespace App\Services\Licensing;

enum ChannelOperation
{
    case WebUi;
    case WindowsActivation;
    case WindowsVerification;
    case AndroidApi;
    case IosApi;
    case AndroidOperationalApi;
    case IosOperationalApi;
    case DesktopOperationalSync;
}
