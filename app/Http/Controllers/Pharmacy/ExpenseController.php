<?php

namespace App\Http\Controllers\Pharmacy;

use App\Http\Controllers\Controller;
use App\Http\Requests\Pharmacy\ReverseAccountingSourceRequest;
use App\Http\Requests\Pharmacy\StoreExpenseRequest;
use App\Models\Expense;
use App\Models\LedgerAccount;
use App\Models\StockLocation;
use App\Services\Branches\WebBranchContext;
use App\Services\DailyClosing\DailyClosingService;
use Illuminate\Http\Request;
use Illuminate\View\View;
use App\Services\Accounting\ExpenseService;
use Illuminate\Http\RedirectResponse;

class ExpenseController extends Controller
{
    public function index(Request $request, WebBranchContext $branch, DailyClosingService $closing): View
    {
        $locations = $branch->locations($request)->orderBy('name')->get();
        $accounts = LedgerAccount::query()->where('is_active', true)->orderBy('code')->get();

        return view('pharmacy.accounting.branch-expenses', [
            'locations' => $locations,
            'expenseAccounts' => $accounts->where('type', 'expense'),
            'paymentAccounts' => $accounts->where('type', 'asset')->whereIn('system_key', ['cash_on_hand', 'bank', 'mobile_money', 'hawala_clearing']),
            'businessDate' => $closing->businessDate(),
            'expenses' => Expense::query()->whereIn('stock_location_id', $locations->pluck('id'))->with('location')->latest('posted_at')->paginate(25),
        ]);
    }

    public function store(StoreExpenseRequest $request, ExpenseService $service, WebBranchContext $branch, DailyClosingService $closing): RedirectResponse
    {
        $data = $request->validated();
        if ($branch->scoped($request)) {
            abort_unless(filled($data['stock_location_id'] ?? null), 403);
            $branch->assertLocation($request, $data['stock_location_id']);
            abort_unless(LedgerAccount::query()->whereKey($data['payment_account_id'])->whereIn('system_key', ['cash_on_hand', 'bank', 'mobile_money', 'hawala_clearing'])->exists(), 403);
            abort_unless($data['business_date'] === $closing->businessDate() && strtoupper($data['currency']) === 'AFN', 422);
            abort_if($closing->salesBlocked(StockLocation::findOrFail($data['stock_location_id'])), 422);
        }
        $expense = $service->post($data, $request->user()->id);

        return back()->with('success', "Expense {$expense->expense_number} posted.");
    }

    public function reverse(
        ReverseAccountingSourceRequest $request,
        Expense $expense,
        ExpenseService $service,
        WebBranchContext $branch,
        DailyClosingService $closing,
    ): RedirectResponse {
        if ($branch->scoped($request)) {
            abort_unless($expense->stock_location_id, 403);
            $branch->assertLocation($request, (string) $expense->stock_location_id);
            abort_if($closing->salesBlocked(StockLocation::findOrFail($expense->stock_location_id)), 422);
        }
        $service->reverse($expense, $request->validated('reason'), $request->user()->id, $branch->scoped($request) ? $closing->businessDate() : null);

        return back()->with('success', "Expense {$expense->expense_number} reversed with an audit journal.");
    }
}
