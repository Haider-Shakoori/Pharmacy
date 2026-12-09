<?php

namespace App\Services\Subscriptions;

enum EntitlementPublicationState: string
{
    case Requested = 'requested';
    case TenantInstalled = 'tenant_installed';
    case Active = 'active';
    case Failed = 'failed';
}
