<?php

namespace App\Services\Licensing;

/**
 * A scoped channel check, not user authorization or a licensing verifier.
 * It intentionally has no middleware registration or request dependency.
 */
final class ChannelPolicyGuard
{
    public function decide(ChannelPolicyEvidence $evidence, ChannelOperation $operation): ChannelPolicyDecision
    {
        if ($evidence->confirmedLegacy) {
            return ChannelPolicyDecision::DelegateLegacy;
        }

        $policy = $evidence->verifiedActivePolicy;
        if ($policy === null) {
            return ChannelPolicyDecision::Deny;
        }

        $claims = $policy->toArray();
        $windows = $claims['desktop'] && $claims['max_windows_devices'] > 0;
        $android = $claims['mobile'] && $claims['max_android_devices'] > 0;
        $ios = $claims['mobile'] && $claims['max_ios_devices'] > 0;

        $enabled = match ($operation) {
            ChannelOperation::WebUi => $claims['web'],
            ChannelOperation::WindowsActivation,
            ChannelOperation::WindowsVerification => $windows,
            ChannelOperation::AndroidApi,
            ChannelOperation::AndroidOperationalApi => $android,
            ChannelOperation::IosApi,
            ChannelOperation::IosOperationalApi => $ios,
            ChannelOperation::DesktopOperationalSync => $windows && $claims['desktop_cloud_sync'],
        };

        return $enabled ? ChannelPolicyDecision::Allow : ChannelPolicyDecision::Deny;
    }
}
