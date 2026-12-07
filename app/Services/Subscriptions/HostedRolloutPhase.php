<?php

namespace App\Services\Subscriptions;

enum HostedRolloutPhase: string
{
    case Ready = 'ready';
    case ShadowInstalled = 'shadow_installed';
    case Held = 'held';
    case EffectiveHeld = 'effective_held';
    case EffectiveReleased = 'effective_released';

    public function isEffective(): bool
    {
        return $this === self::EffectiveHeld || $this === self::EffectiveReleased;
    }
}
