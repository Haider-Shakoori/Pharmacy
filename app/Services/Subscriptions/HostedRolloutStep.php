<?php

namespace App\Services\Subscriptions;

enum HostedRolloutStep: string
{
    case WaitForApproval = 'wait_for_approval';
    case InstallTenantShadow = 'install_tenant_shadow';
    case HoldCentralFence = 'hold_central_fence';
    case HoldTenantFence = 'hold_tenant_fence';
    case PromoteTenant = 'promote_tenant';
    case ConfirmCentral = 'confirm_central';
    case ReleaseTenantFence = 'release_tenant_fence';
    case ReleaseCentralFence = 'release_central_fence';
    case Complete = 'complete';
    case Quarantine = 'quarantine';
}
