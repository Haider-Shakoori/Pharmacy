<?php

namespace App\Http\Middleware;

use App\Services\Licensing\ChannelOperation;
use App\Services\Licensing\ChannelPolicyDecision;
use App\Services\Licensing\ChannelPolicyGuard;
use App\Services\Licensing\HostedChannelAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The tenant domain has already been resolved by tenancy middleware. */
final readonly class RequirePharmacyWebChannel
{
    public function __construct(
        private HostedChannelAccess $access,
        private ChannelPolicyGuard $guard,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (config('license_channel_access.enabled') !== true
            && config('license_standalone_activation.enabled') !== true
            && config('license_released_mobile.enabled') !== true) {
            return $next($request);
        }

        $decision = $this->guard->decide($this->access->webEvidence(), ChannelOperation::WebUi);
        abort_if($decision === ChannelPolicyDecision::Deny, 403,
            'This subscription does not authorize the pharmacy web application.');

        if (! $request->isMethodSafe() && $request->user('web') !== null && ! $request->routeIs('pharmacy.login.store')) {
            return $this->access->mutateWeb(fn (): Response => $next($request));
        }

        return $next($request);
    }
}
