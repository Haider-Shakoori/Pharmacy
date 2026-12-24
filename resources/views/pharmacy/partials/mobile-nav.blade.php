<nav aria-label="Mobile pharmacy modules" class="grid gap-1 px-4 py-3 text-sm">
    @if(auth()->user()->branch_access_mode !== 'all')
        @include('pharmacy.partials._branch-nav')
    @else

    @if (auth()->user()->hasPermission('dashboard.view'))
        <a href="{{ route('pharmacy.dashboard') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.dashboard') }}</a>
        <a href="{{ route('pharmacy.alerts.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.alerts') }}</a>
    @endif
    @if (auth()->user()->hasPermission('pos.sell'))
        <a href="{{ route('pharmacy.pos.index') }}" class="rounded-lg bg-blue-50 px-3 py-2 font-bold text-blue-800">{{ __('pharmacy.nav.pos') }}</a>
    @endif
    @if (auth()->user()->hasPermission('pos.sell'))
        <a href="{{ route('pharmacy.pos.invoices') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.pos_invoices') }}</a>
    @endif
    @if (auth()->user()->hasPermission('customers.manage'))
        <a href="{{ route('pharmacy.customers.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.customers') }}</a>
    @endif
    @if (auth()->user()->hasPermission('medicines.manage'))
        <a href="{{ route('pharmacy.medicines.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.medicines') }}</a>
        <a href="{{ route('pharmacy.labels.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('labels.page_title') }}</a>
    @endif
    @if (auth()->user()->hasAnyPermission(['purchases.manage', 'purchases.approve', 'purchases.pay']))
        <a href="{{ route('pharmacy.purchase-orders.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.purchasing') }}</a>
    @endif
    @if (auth()->user()->hasPermission('purchases.manage'))
        <a href="{{ route('pharmacy.suppliers.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.supplier_list') }}</a>
    @endif
    @if (auth()->user()->hasPermission('inventory.manage'))
        <a href="{{ route('pharmacy.inventory.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.inventory') }}</a>
    @endif
    @if (auth()->user()->hasPermission('daily_closing.perform'))
        <a href="{{ route('pharmacy.daily-closing.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.daily_closing') }}</a>
    @endif
    @if (auth()->user()->hasPermission('safe.view'))
        <a href="{{ route('pharmacy.safe.index') }}" class="rounded-lg bg-amber-50 px-3 py-2 font-bold text-amber-900">{{ __('safe.nav') }}</a>
    @endif
    @if (auth()->user()->hasPermission('users.manage'))
        <a href="{{ route('pharmacy.users.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.users') }}</a>
    @endif
    @if (auth()->user()->hasPermission('roles.manage'))
        <a href="{{ route('pharmacy.roles.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.roles_permissions') }}</a>
    @endif
    @if (auth()->user()->hasPermission('reports.view'))
        <a href="{{ route('pharmacy.reports.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.reports') }}</a>
    @endif
    @if (auth()->user()->hasPermission('accounting.manage'))
        <a href="{{ route('pharmacy.accounting.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">Accounting</a>
        <a href="{{ route('pharmacy.accounting.expenses.index') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('branches.expenses') }}</a>
    @endif
    @if (auth()->user()->hasPermission('settings.manage'))
        <a href="{{ route('pharmacy.settings.edit') }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.settings') }}</a>
    @endif
    <a href="{{ config('pharmacy.mobile.android_download_url') }}" download class="rounded-lg bg-blue-50 px-3 py-2 font-bold text-blue-800">Download Android App</a>
    @endif
</nav>
