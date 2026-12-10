<?php

namespace App\Http\Middleware;

use App\Models\Plan;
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
        $tenant = DB::connection('tenant');
        $operation = function () use ($request, $next): Response {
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
                'pharmacy.pos.held.index', 'pharmacy.pos.held.store', 'pharmacy.pos.held.resume', 'pharmacy.pos.held.checkout',
                'pharmacy.inventory.index', 'pharmacy.inventory.show', 'pharmacy.inventory.export',
                'pharmacy.inventory.import-template', 'pharmacy.inventory.import',
                'pharmacy.daily-closing.index', 'pharmacy.daily-closing.shifts.open', 'pharmacy.daily-closing.shifts.close',
                'pharmacy.daily-closing.finalize', 'pharmacy.daily-closing.approve', 'pharmacy.daily-closing.reopen',
                'pharmacy.customers.index', 'pharmacy.customers.show', 'pharmacy.customers.payments.store', 'pharmacy.customers.payments.receipt',
                'pharmacy.customers.statement', 'pharmacy.customers.bulk-payment', 'pharmacy.customers.combined-receipt',
                'pharmacy.customers.payments.reverse', 'pharmacy.returns.create', 'pharmacy.returns.store',
                'pharmacy.suppliers.index', 'pharmacy.suppliers.edit', 'pharmacy.suppliers.statement', 'pharmacy.suppliers.payments.receipt',
                'pharmacy.supplier-payments.store', 'pharmacy.suppliers.bulk-payment', 'pharmacy.suppliers.combined-receipt', 'pharmacy.suppliers.payments.reverse',
                'pharmacy.safe.index', 'pharmacy.safe.safes.store', 'pharmacy.safe.movements.store', 'pharmacy.safe.pos-transfers.store',
                'pharmacy.safe.closing.finalize', 'pharmacy.safe.closing.approve', 'pharmacy.safe.closing.reopen',
                'pharmacy.accounting.expenses.index', 'pharmacy.accounting.expenses.store', 'pharmacy.accounting.expenses.reverse',
                'pharmacy.purchase-orders.index', 'pharmacy.purchase-orders.create', 'pharmacy.purchase-orders.store', 'pharmacy.purchase-orders.show',
                'pharmacy.purchase-orders.edit', 'pharmacy.purchase-orders.update', 'pharmacy.purchase-orders.submit', 'pharmacy.purchase-orders.approve', 'pharmacy.purchase-orders.cancel',
                'pharmacy.purchase-receipts.create', 'pharmacy.purchase-receipts.store', 'pharmacy.purchase-invoices.store', 'pharmacy.inventory.receipts.post',
                'pharmacy.inventory.adjustments.store', 'pharmacy.inventory.status',
                'pharmacy.purchase-orders.return-line', 'pharmacy.purchase-orders.reverse-unpaid', 'pharmacy.purchase-orders.apply-supplier-credit',
                'pharmacy.alerts.index', 'pharmacy.returns.index',
            ), 403, 'This module is not available to branch-restricted users until its branch policy is verified.');

            return $next($request);
        };

        // Released channel middleware owns the outer tenant transaction.
        // A nested transaction invalidates the exact quota execution scope.
        if ($tenant->transactionLevel() !== 0) {
            return $operation();
        }

        // Branch provisioning needs central locks before tenant locks.
        if ($request->routeIs('pharmacy.inventory.branches.store')) {
            return DB::connection('central')->transaction(function () use ($tenant, $operation): Response {
                $subscription = tenant()->subscription()->lockForUpdate()->first();
                if ($subscription !== null) {
                    Plan::query()->lockForUpdate()->find($subscription->plan_id);
                }

                return $tenant->transaction($operation);
            });
        }

        return $tenant->transaction($operation);
    }
}
