<?php

namespace App\Enums;

enum SubscriptionEdition: string
{
    case DesktopOnly = 'desktop_only';
    case WebOnly = 'web_only';
    case MobileOnly = 'mobile_only';
    case AllInOne = 'all_in_one';
    case Custom = 'custom';

    /**
     * Operational sync here means desktop-to-cloud replication.
     * Mobile API access and its offline convergence are independent.
     *
     * @return array{web: bool, desktop: bool, mobile: bool, desktop_cloud_sync: bool}|null
     */
    public function fixedChannels(): ?array
    {
        return match ($this) {
            self::DesktopOnly => ['web' => false, 'desktop' => true, 'mobile' => false, 'desktop_cloud_sync' => false],
            self::WebOnly => ['web' => true, 'desktop' => false, 'mobile' => false, 'desktop_cloud_sync' => false],
            self::MobileOnly => ['web' => false, 'desktop' => false, 'mobile' => true, 'desktop_cloud_sync' => false],
            self::AllInOne => ['web' => true, 'desktop' => true, 'mobile' => true, 'desktop_cloud_sync' => true],
            self::Custom => null,
        };
    }
}
