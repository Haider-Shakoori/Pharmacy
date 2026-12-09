<?php

namespace App\Services\Licensing;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;

interface AuthenticatedChannelEvidenceProvider
{
    /**
     * Resolve the authenticated principal's tenant, activation and applicable
     * publication using trusted server state and the already configured route.
     * Never accept client-supplied policy, tenant ownership, or legacy flags.
     * Null or inconsistent publication state must be represented as unverified;
     * only positively established legacy contracts can delegate.
     */
    public function forAuthenticated(
        Request $request,
        Authenticatable $principal,
        ChannelOperation $operation,
    ): ChannelPolicyEvidence;
}
