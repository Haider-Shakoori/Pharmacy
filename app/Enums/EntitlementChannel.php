<?php

namespace App\Enums;

enum EntitlementChannel: string
{
    case Web = 'web';
    case Windows = 'windows';
    case Android = 'android';
    case Ios = 'ios';
    case DesktopCloudSync = 'desktop_cloud_sync';
    case LanTerminal = 'lan_terminal';
}
