<a href="{{ route('pharmacy.branches.workspace') }}" class="block rounded-lg bg-blue-50 px-3 py-2.5 text-sm font-bold text-blue-800">{{ __('branches.workspace') }}</a>
@if(auth()->user()->hasPermission('pos.sell'))
    <a href="{{ route('pharmacy.pos.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('pharmacy.nav.pos') }}</a>
    <a href="{{ route('pharmacy.pos.invoices') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('branches.invoices') }}</a>
@endif
@if(auth()->user()->hasPermission('inventory.manage'))
    <a href="{{ route('pharmacy.inventory.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('pharmacy.nav.inventory') }}</a>
@endif

@if(auth()->user()->hasPermission('reports.view'))<a class="rounded-xl border px-4 py-2" href="{{ route('pharmacy.branches.reports.index') }}">{{ __('branches.financial_reports') }}</a>@endif

@if(auth()->user()->hasPermission('daily_closing.perform'))
    <a href="{{ route('pharmacy.daily-closing.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('branches.daily_closing') }}</a>
@endif

@if(auth()->user()->hasPermission('customers.manage'))
    <a href="{{ route('pharmacy.customers.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('pharmacy.nav.customers') }}</a>
@endif

@if(auth()->user()->hasPermission('purchases.manage'))
    <a href="{{ route('pharmacy.suppliers.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('accounts.suppliers') }}</a>
@endif

@if(auth()->user()->hasPermission('safe.view'))
    <a href="{{ route('pharmacy.safe.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('safe.nav') }}</a>
@endif
@if(auth()->user()->hasPermission('accounting.manage'))
    <a href="{{ route('pharmacy.accounting.expenses.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('branches.expenses') }}</a>
@endif

@if(auth()->user()->hasPermission('purchases.manage'))
    <a href="{{ route('pharmacy.purchase-orders.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('pharmacy.nav.purchases') }}</a>
@endif

@if(auth()->user()->hasPermission('dashboard.view'))
    <a href="{{ route('pharmacy.alerts.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('pharmacy.alerts.title') }}</a>
@endif
@if(auth()->user()->hasPermission('returns.manage'))
    <a href="{{ route('pharmacy.returns.index') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('branches.return_history') }}</a>
@endif
