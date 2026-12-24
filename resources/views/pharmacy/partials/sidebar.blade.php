<div class="flex h-full min-h-screen flex-col">
    <div class="border-b border-slate-100 px-6 py-6">
        <div class="flex items-center gap-3">
            <div class="grid h-11 w-11 place-items-center rounded-xl bg-blue-600 text-lg font-black text-white">Rx</div>
            <div class="dt-sidebar-copy">
                <p class="font-bold text-slate-900">{{ __('pharmacy.product') }}</p>
                <p class="text-xs text-slate-500">Afghanistan • AFN</p>
            </div>
        </div>
    </div>

    <nav aria-label="Pharmacy modules" class="flex-1 space-y-1 px-4 py-5">
    @if(auth()->user()->branch_access_mode !== 'all')
        @include('pharmacy.partials._branch-nav')
    @else

        <p class="dt-nav-label">Workspace</p>
        @if (auth()->user()->hasPermission('dashboard.view'))
            <a href="{{ route('pharmacy.dashboard') }}" aria-current="{{ request()->routeIs('pharmacy.dashboard') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold {{ request()->routeIs('pharmacy.dashboard') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.dashboard') }}</a>
            <a href="{{ route('pharmacy.alerts.index') }}" aria-current="{{ request()->routeIs('pharmacy.alerts.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold {{ request()->routeIs('pharmacy.alerts.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.alerts') }}</a>
        @endif
        @if (auth()->user()->hasPermission('pos.sell'))
            <a href="{{ route('pharmacy.pos.index') }}" aria-current="{{ request()->routeIs('pharmacy.pos.index') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-bold {{ request()->routeIs('pharmacy.pos.index') ? 'bg-blue-50 text-blue-800' : 'text-emerald-700 hover:bg-blue-50' }}">{{ __('pharmacy.nav.pos') }}</a>
            <a href="{{ route('pharmacy.pos.invoices') }}" aria-current="{{ request()->routeIs('pharmacy.pos.invoices', 'pharmacy.pos.receipt') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.pos.invoices', 'pharmacy.pos.receipt') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.pos_invoices') }}</a>
        @endif
        @if (auth()->user()->hasPermission('customers.manage'))
            <a href="{{ route('pharmacy.customers.index') }}" aria-current="{{ request()->routeIs('pharmacy.customers.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.customers.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.customers') }}</a>
        @endif
        @if (auth()->user()->hasPermission('users.manage'))
            <a href="{{ route('pharmacy.users.index') }}" aria-current="{{ request()->routeIs('pharmacy.users.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.users.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.users') }}</a>
        @endif
        @if (auth()->user()->hasPermission('roles.manage'))
            <a href="{{ route('pharmacy.roles.index') }}" aria-current="{{ request()->routeIs('pharmacy.roles.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.roles.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.roles_permissions') }}</a>
        @endif
        @if (auth()->user()->hasPermission('settings.manage'))
            <a href="{{ route('pharmacy.settings.edit') }}" aria-current="{{ request()->routeIs('pharmacy.settings.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.settings.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.settings') }}</a>
        @endif

        <div class="my-3 border-t border-slate-100"></div>
        <p class="dt-nav-label">Operations</p>
        @if (auth()->user()->hasPermission('medicines.manage'))
            <a href="{{ route('pharmacy.medicines.index') }}" aria-current="{{ request()->routeIs('pharmacy.medicines.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.medicines.*') || request()->routeIs('pharmacy.medicine-references.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.medicines') }}</a>
            <a href="{{ route('pharmacy.labels.index') }}" aria-current="{{ request()->routeIs('pharmacy.labels.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.labels.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('labels.page_title') }}</a>
        @endif
        @if (auth()->user()->hasAnyPermission(['purchases.manage', 'purchases.approve', 'purchases.pay']))
            <a href="{{ route('pharmacy.purchase-orders.index') }}" aria-current="{{ request()->routeIs('pharmacy.purchase-*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.purchase-*') || request()->routeIs('pharmacy.supplier-payments.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.purchasing') }}</a>
        @endif
        @if (auth()->user()->hasPermission('purchases.manage'))
            <a href="{{ route('pharmacy.suppliers.index') }}" aria-current="{{ request()->routeIs('pharmacy.suppliers.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.suppliers.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.supplier_list') }}</a>
        @endif
        @if (auth()->user()->hasPermission('inventory.manage'))
            <a href="{{ route('pharmacy.inventory.index') }}" aria-current="{{ request()->routeIs('pharmacy.inventory.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.inventory.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.inventory') }}</a>
        @endif
        @if (auth()->user()->hasPermission('daily_closing.perform'))
            <a href="{{ route('pharmacy.daily-closing.index') }}" aria-current="{{ request()->routeIs('pharmacy.daily-closing.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.daily-closing.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('pharmacy.nav.daily_closing') }}</a>
        @endif
        @if (auth()->user()->hasPermission('safe.view'))
            <a href="{{ route('pharmacy.safe.index') }}" aria-current="{{ request()->routeIs('pharmacy.safe.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-bold {{ request()->routeIs('pharmacy.safe.*') ? 'bg-amber-50 text-amber-900' : 'text-amber-800 hover:bg-amber-50' }}">{{ __('safe.nav') }}</a>
        @endif
        @if (auth()->user()->hasPermission('reports.view'))
            <a href="{{ route('pharmacy.reports.index') }}" aria-current="{{ request()->routeIs('pharmacy.reports.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.reports.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">Reports</a>
        @endif
        @if (auth()->user()->hasPermission('accounting.manage'))
            <a href="{{ route('pharmacy.accounting.index') }}" aria-current="{{ (request()->routeIs('pharmacy.accounting.*') && !request()->routeIs('pharmacy.accounting.expenses.*')) ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ (request()->routeIs('pharmacy.accounting.*') && !request()->routeIs('pharmacy.accounting.expenses.*')) ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">Accounting</a>
            <a href="{{ route('pharmacy.accounting.expenses.index') }}" aria-current="{{ request()->routeIs('pharmacy.accounting.expenses.*') ? 'page' : 'false' }}" class="block rounded-lg px-3 py-2.5 text-sm font-medium {{ request()->routeIs('pharmacy.accounting.expenses.*') ? 'bg-blue-50 text-blue-800' : 'text-slate-600 hover:bg-slate-50' }}">{{ __('branches.expenses') }}</a>
        @endif

        <div class="my-3 border-t border-slate-100"></div>
        <a href="{{ config('pharmacy.mobile.android_download_url') }}" download
           class="flex items-center justify-between rounded-lg bg-emerald-50 px-3 py-2.5 text-sm font-bold text-emerald-800 hover:bg-emerald-100">
            <span>Download Android App</span>
            <span class="rounded bg-emerald-700 px-1.5 py-0.5 text-[10px] text-white">APK</span>
        </a>
        @endif
</nav>

    <div class="dt-sidebar-footer border-t border-slate-100 p-4">
        <div class="rounded-xl bg-slate-900 p-4 text-white">
            <p class="text-xs font-semibold uppercase tracking-wider text-teal-300">{{ __('pharmacy.low_bandwidth') }}</p>
            <p class="mt-1 text-xs leading-5 text-slate-300">Server-rendered UI, compact assets and offline-first Android synchronization.</p>
        </div>
    </div>
</div>
