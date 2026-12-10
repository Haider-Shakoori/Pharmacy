<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Services\Alerts\OperationalAlertService;
use App\Services\Branches\WebBranchContext;
use App\Support\Tenancy\TenantContext;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class AlertController extends Controller
{
    public function __invoke(
        Request $request,
        TenantContext $tenantContext,
        OperationalAlertService $alerts,
        WebBranchContext $branch,
    ): View {
        $tenant = $tenantContext->tenant();
        $scoped = $branch->scoped($request);
        $locations = $scoped ? $branch->locations($request)->pluck('id')->all() : null;

        return view('pharmacy.alerts.index', [
            'tenant' => $tenant,
            'alerts' => $alerts->snapshot($tenant, $locations),
            'scoped' => $scoped,
            'history' => $scoped ? collect() : $request->user()->notifications()->latest()->limit(100)->get(),
            'unreadCount' => $scoped ? 0 : $request->user()->unreadNotifications()->count(),
        ]);
    }
}
