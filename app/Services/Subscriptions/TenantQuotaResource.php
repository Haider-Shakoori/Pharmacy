<?php

namespace App\Services\Subscriptions;

enum TenantQuotaResource: string
{
    case User = 'users';
    case Branch = 'branches';

}
