<?php

namespace App\Http\Middleware;

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;

final class RequireRecoveryStagingCsrf extends PreventRequestForgery
{
    // The browser's fetch metadata is not sufficient for a recovery.
    protected function hasValidOrigin($request): bool
    {
        return false;
    }
}
