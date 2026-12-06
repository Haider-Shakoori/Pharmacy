<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

/** Fail closed for assigned users until each legacy route is explicitly audited. */
final class EnforceWebBranchScope
{
    public function handle(Request $request, Closure $next): Response
    {
        $connection = DB::connection('tenant');
        $authorize = function () use ($request, $next): Response {
            $user = User::query()->whereKey($request->user()->id)->where('is_active', true)->lockForUpdate()->firstOrFail();
            $request->setUserResolver(fn () => $user);
            auth()->setUser($user);

            if ($user->branch_access_mode === 'all') {
                return $next($request);
            }
            if ($request->routeIs('pharmacy.dashboard')) {
                return redirect()->route('pharmacy.branches.workspace');
            }
            abort_unless($user->branch_access_mode === 'assigned' && $request->routeIs(
                'pharmacy.branches.workspace', 'pharmacy.branches.select', 'pharmacy.access.branch-scope',
                'pharmacy.transfers.index', 'pharmacy.transfers.store', 'pharmacy.transfers.transition',
                'pharmacy.branches.reports.index', 'pharmacy.branches.reports.export',
                'pharmacy.pos.index', 'pharmacy.pos.search', 'pharmacy.pos.invoices', 'pharmacy.pos.store', 'pharmacy.pos.receipt',
                'pharmacy.inventory.index', 'pharmacy.inventory.show',
            ), 403, 'This module is not available to branch-restricted users until its branch policy is verified.');

            return $next($request);
        };

        return $connection->transactionLevel() === 0 ? $connection->transaction($authorize) : $authorize();
    }
}
