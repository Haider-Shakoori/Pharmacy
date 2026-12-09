<?php

namespace App\Services\Subscriptions;

enum TrialReviewSignal: string
{
    case VerifiedDeviceReuse = 'verified_device_reuse';
    case SharedNetwork = 'shared_network';
    case MinorHardwareChange = 'minor_hardware_change';
}
