<?php

namespace App\Http\Middleware;

use App\Services\Licensing\AuthenticatedChannelEvidenceProvider;
use App\Services\Licensing\ChannelOperation;
use App\Services\Licensing\ChannelPolicyDecision;
use App\Services\Licensing\ChannelPolicyEvidence;
use App\Services\Licensing\ChannelPolicyGuard;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use LogicException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

final readonly class RequireLicensedChannel
{
    public function __construct(
        private ChannelPolicyGuard $guard,
        private ?AuthenticatedChannelEvidenceProvider $provider = null,
    ) {}

    /**
     * Operation and authentication guard are static route configuration, not
     * request parameters. Run only after that route establishes authentication.
     */
    public function handle(Request $request, Closure $next, string $operation, ?string $authGuard = null): Response
    {
        if (config('license_channel_access.enabled') !== true) {
            return $next($request);
        }

        $principal = $request->user($authGuard);
        if (! $principal instanceof Authenticatable) {
            throw new AuthenticationException(guards: $authGuard === null ? [] : [$authGuard]);
        }

        $channel = match ($operation) {
            'web-ui' => ChannelOperation::WebUi,
            'windows-activation' => ChannelOperation::WindowsActivation,
            'windows-verification' => ChannelOperation::WindowsVerification,
            'android-api' => ChannelOperation::AndroidApi,
            'ios-api' => ChannelOperation::IosApi,
            'android-operational-api' => ChannelOperation::AndroidOperationalApi,
            'ios-operational-api' => ChannelOperation::IosOperationalApi,
            'desktop-operational-sync' => ChannelOperation::DesktopOperationalSync,
            default => throw new LogicException('A supported licensed channel must be configured on the route.'),
        };

        $evidence = $this->provider?->forAuthenticated($request, $principal, $channel)
            ?? ChannelPolicyEvidence::projectedPolicyUnverified();

        return match ($this->guard->decide($evidence, $channel)) {
            ChannelPolicyDecision::Allow, ChannelPolicyDecision::DelegateLegacy => $next($request),
            ChannelPolicyDecision::Deny => throw new AccessDeniedHttpException('Access to this application channel is not authorized.'),
        };
    }
}
