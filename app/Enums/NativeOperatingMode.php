<?php

namespace App\Enums;

enum NativeOperatingMode: string
{
    case Disabled = 'disabled';
    case StandaloneOffline = 'standalone_offline';
    case OnlineOnly = 'online_only';
    case Hybrid = 'hybrid';

    public function allowsLocalTransactions(): bool
    {
        return in_array($this, [self::StandaloneOffline, self::Hybrid], true);
    }

    public function allowsCloudOperations(): bool
    {
        return in_array($this, [self::OnlineOnly, self::Hybrid], true);
    }
}
