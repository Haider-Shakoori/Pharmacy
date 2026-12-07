<?php

namespace App\Http\Middleware;

use App\Services\Access\BranchAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnforceWebBranchScope
{
    // Explicit allowlist: new or pharmacy-wide routes require a scope review.
    private const SCOPED_ROUTES = [
        'pharmacy.dashboard', 'pharmacy.reports.index', 'pharmacy.reports.export',
        'pharmacy.pos.index', 'pharmacy.pos.search', 'pharmacy.pos.invoices',
        'pharmacy.pos.store', 'pharmacy.pos.receipt',
        'pharmacy.pos.held.index', 'pharmacy.pos.held.store',
        'pharmacy.pos.held.resume', 'pharmacy.pos.held.checkout',
        'pharmacy.returns.create', 'pharmacy.returns.store',
        'pharmacy.inventory.index', 'pharmacy.inventory.show',
        'pharmacy.inventory.locations', 'pharmacy.inventory.import-template',
        'pharmacy.inventory.import', 'pharmacy.inventory.adjustments.store',
        'pharmacy.inventory.status', 'pharmacy.inventory.export',
        'pharmacy.daily-closing.index', 'pharmacy.daily-closing.shifts.open',
        'pharmacy.daily-closing.shifts.close', 'pharmacy.daily-closing.finalize',
        'pharmacy.daily-closing.approve', 'pharmacy.daily-closing.reopen',
        'pharmacy.safe.index', 'pharmacy.safe.safes.store',
        'pharmacy.safe.movements.store', 'pharmacy.safe.pos-transfers.store',
        'pharmacy.safe.closing.finalize', 'pharmacy.safe.closing.approve',
        'pharmacy.safe.closing.reopen',
        'pharmacy.customers.index', 'pharmacy.customers.create',
        'pharmacy.customers.store', 'pharmacy.customers.show',
        'pharmacy.customers.payments.store', 'pharmacy.customers.payments.receipt',
    ];

    public static function allowsRoute(?string $name): bool
    {
        return in_array($name, self::SCOPED_ROUTES, true);
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && BranchAccess::restricted($user)) {
            abort_unless(self::allowsRoute($request->route()?->getName()), 403, __('branch_access.central_only'));
        }

        return $next($request);
    }
}
