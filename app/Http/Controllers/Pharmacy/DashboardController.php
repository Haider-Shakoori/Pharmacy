<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Models\Customer;
use App\Models\Medicine;
use App\Models\ProductBatch;
use App\Models\PurchaseOrder;
use App\Models\Sale;
use App\Models\SafeMovement;
use App\Models\Supplier;
use App\Services\Access\BranchAccess;
use App\Services\Alerts\OperationalAlertService;
use App\Services\DailyClosing\BusinessDateResolver;
use App\Support\Tenancy\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class DashboardController extends Controller
{
    /**
     * Keep the first screen fast: only fetch figures rendered by dashboard-screenshot.
     * Charts are aggregated in SQL, never hydrated as a full year of Sale models.
     */
    public function __invoke(
        Request $request,
        TenantContext $tenantContext,
        OperationalAlertService $alerts,
    ): View {
        $tenant = $tenantContext->tenant();
        if (BranchAccess::restricted($request->user())) {
            $date = app(BusinessDateResolver::class)->resolve($tenant);
            $user = $request->user();
            $locations = BranchAccess::locations($user)->with('branch')->where('is_active', true)->orderBy('name')->get();
            $sales = BranchAccess::scope(Sale::query(), $user)->where('status', 'completed')->whereDate('business_date', $date);
            $stock = BranchAccess::scope(ProductBatch::query(), $user)->where('available_quantity', '>', 0);

            return view('pharmacy.branch-dashboard', [
                'locations' => $locations,
                'salesCount' => $sales->clone()->count(),
                'salesTotal' => $sales->clone()->sum('grand_total'),
                'stockCount' => $stock->clone()->count(),
                'recentSales' => $sales->clone()->with('location')->latest('completed_at')->limit(10)->get(),
            ]);
        }
        $alertSnapshot = app()->runningUnitTests()
            ? $alerts->dashboardSnapshot($tenant)
            : Cache::store('file')->remember(
                'pharmacy:dashboard:alerts:'.$tenant->getTenantKey(),
                now()->addSeconds(25),
                fn (): array => $alerts->dashboardSnapshot($tenant)
            );
        $businessDate = $alertSnapshot['business_date'];
        $date = CarbonImmutable::parse($businessDate);
        $start30 = $date->subDays(29)->toDateString();
        $start12 = $date->subMonths(11)->startOfMonth()->toDateString();
        $nextBusinessDate = $date->addDay()->toDateString();

        $recentSales = Sale::query()->where('status', 'completed')
            ->with(['customer:id,name', 'payments:id,sale_id,method'])
            ->withCount('lines')
            ->orderByDesc('completed_at')->limit(5)
            ->get(['id', 'sale_number', 'customer_id', 'grand_total', 'payment_status', 'completed_at']);

        // Aggregate on the database server, returning at most 30 daily rows.
        $dailySales = Sale::query()->where('status', 'completed')
            ->where('business_date', '>=', $start30)
            ->where('business_date', '<', $nextBusinessDate)
            ->selectRaw('business_date, COUNT(*) AS invoices, COALESCE(SUM(grand_total), 0) AS revenue')
            ->groupBy('business_date')->get()
            ->keyBy(fn ($row) => substr((string) $row->business_date, 0, 10));

        // Never use the cached alert snapshot for financial totals. The chart and
        // headline must come from the same current SQL aggregate after a sale/sync.
        $todayRow = $dailySales->get($businessDate);
        $todaySales = (float) ($todayRow?->revenue ?? 0);
        $todayTransactions = (int) ($todayRow?->invoices ?? 0);

        $driver = Sale::query()->getConnection()->getDriverName();
        $hourExpression = $driver === 'sqlite' ? "strftime('%H', completed_at)" : 'HOUR(completed_at)';
        $monthExpression = $driver === 'sqlite' ? "strftime('%Y-%m', business_date)" : "DATE_FORMAT(business_date, '%Y-%m')";

        $hourlySales = Sale::query()->where('status', 'completed')
            ->where('business_date', '>=', $businessDate)->where('business_date', '<', $nextBusinessDate)
            ->whereNotNull('completed_at')
            ->selectRaw($hourExpression.' AS sale_hour, COUNT(*) AS invoices, COALESCE(SUM(grand_total), 0) AS revenue')
            ->groupByRaw($hourExpression)->get()->keyBy(fn ($row) => (int) $row->sale_hour);

        // The former version loaded every completed sale for 12 months into PHP.
        $monthlySales = Sale::query()->where('status', 'completed')
            ->where('business_date', '>=', $start12)
            ->where('business_date', '<', $nextBusinessDate)
            ->selectRaw($monthExpression.' AS month_key, COUNT(*) AS invoices, COALESCE(SUM(grand_total), 0) AS revenue')
            ->groupByRaw($monthExpression)->get()->keyBy('month_key');

        $chartSeries = [
            'today' => collect(range(0, 23))->map(fn ($hour) => [
                'label' => $hour === 0 ? '12AM' : ($hour < 12 ? $hour.'AM' : ($hour === 12 ? '12PM' : ($hour - 12).'PM')),
                'sales' => (float) ($hourlySales->get($hour)?->revenue ?? 0),
                'invoices' => (int) ($hourlySales->get($hour)?->invoices ?? 0),
            ])->all(),
            'week' => collect(range(6, 0))->map(function ($offset) use ($date, $dailySales) {
                $day = $date->subDays($offset);
                $row = $dailySales->get($day->toDateString());
                return ['label' => $day->format('D'), 'sales' => (float) ($row?->revenue ?? 0),
                    'invoices' => (int) ($row?->invoices ?? 0)];
            })->all(),
            'month' => collect(range(29, 0))->map(function ($offset) use ($date, $dailySales) {
                $day = $date->subDays($offset);
                $row = $dailySales->get($day->toDateString());
                return ['label' => $day->format('d M'), 'sales' => (float) ($row?->revenue ?? 0),
                    'invoices' => (int) ($row?->invoices ?? 0)];
            })->all(),
            'year' => collect(range(11, 0))->map(function ($offset) use ($date, $monthlySales) {
                $month = $date->subMonths($offset);
                $row = $monthlySales->get($month->format('Y-m'));
                return ['label' => $month->format('M'), 'sales' => (float) ($row?->revenue ?? 0),
                    'invoices' => (int) ($row?->invoices ?? 0)];
            })->all(),
        ];

        $purchasesToday = PurchaseOrder::query()->where('order_date', $businessDate)
            ->selectRaw('COUNT(*) AS orders, COALESCE(SUM(grand_total), 0) AS total')->first();

        $monthPurchaseValue = (float) PurchaseOrder::query()
            ->whereBetween('order_date', [$date->startOfMonth()->toDateString(), $businessDate])
            ->sum('grand_total');

        $cashSafeBalance = (float) SafeMovement::query()->selectRaw(
            "COALESCE(SUM(CASE WHEN direction = 'in' THEN amount ELSE -amount END), 0) AS balance"
        )->value('balance');

        return view('pharmacy.dashboard', [
            'tenant' => $tenant,
            'alerts' => $alertSnapshot,
            'businessDate' => $businessDate,
            'todaySales' => $todaySales,
            'todayTransactions' => $todayTransactions,
            'todayPurchaseValue' => (float) ($purchasesToday?->total ?? 0),
            'purchaseOrdersToday' => (int) ($purchasesToday?->orders ?? 0),
            'cashSafeBalance' => $cashSafeBalance,
            'recentSales' => $recentSales,
            'chartSeries' => $chartSeries,
            'monthSalesValue' => (float) ($monthlySales->get($date->format('Y-m'))?->revenue ?? 0),
            'monthPurchaseValue' => $monthPurchaseValue,
            'activeCustomers' => Customer::query()->where('is_active', true)->count(),
            'overviewMedicines' => Medicine::query()->count(),
            'overviewBatches' => ProductBatch::query()->count(),
            'overviewSuppliers' => Supplier::query()->count(),
        ]);
    }
}
