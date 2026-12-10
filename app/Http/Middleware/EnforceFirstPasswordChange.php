<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class EnforceFirstPasswordChange
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user('web')?->must_change_password) {
            return redirect()->route('pharmacy.password.change');
        }

        return $next($request);
    }
}
