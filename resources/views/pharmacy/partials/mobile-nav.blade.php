<nav aria-label="Mobile pharmacy modules" class="grid gap-1 px-4 py-3 text-sm">
    @if (auth()->user()->hasPermission('dashboard.view'))
        <a href="{{ route('pharmacy.dashboard') }}" aria-current="{{ request()->routeIs('pharmacy.dashboard') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.dashboard') }}</a>
        @if (!auth()->user()->branch_access_restricted)
            <a href="{{ route('pharmacy.alerts.index') }}" aria-current="{{ request()->routeIs('pharmacy.alerts.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.alerts') }}</a>
        @endif
    @endif
    @if (auth()->user()->hasPermission('pos.sell'))
        <a href="{{ route('pharmacy.pos.index') }}" aria-current="{{ request()->routeIs('pharmacy.pos.index') ? 'page' : 'false' }}" class="rounded-lg bg-blue-50 px-3 py-2 font-bold text-blue-800">{{ __('pharmacy.nav.pos') }}</a>
    @endif
    @if (auth()->user()->hasPermission('pos.sell'))
        <a href="{{ route('pharmacy.pos.invoices') }}" aria-current="{{ request()->routeIs('pharmacy.pos.invoices') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.pos_invoices') }}</a>
    @endif
    @if (auth()->user()->hasPermission('customers.manage'))
        <a href="{{ route('pharmacy.customers.index') }}" aria-current="{{ request()->routeIs('pharmacy.customers.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.customers') }}</a>
    @endif
    @if (!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('medicines.manage'))
        <a href="{{ route('pharmacy.medicines.index') }}" aria-current="{{ request()->routeIs('pharmacy.medicines.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.medicines') }}</a>
        <a href="{{ route('pharmacy.labels.index') }}" aria-current="{{ request()->routeIs('pharmacy.labels.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.medicine_labels') }}</a>
    @endif
    @if (!auth()->user()->branch_access_restricted && auth()->user()->hasAnyPermission(['purchases.manage', 'purchases.approve', 'purchases.pay']))
        <a href="{{ route('pharmacy.purchase-orders.index') }}" aria-current="{{ request()->routeIs('pharmacy.purchase-*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.purchasing') }}</a>
    @endif
    @if (!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('purchases.manage'))
        <a href="{{ route('pharmacy.suppliers.index') }}" aria-current="{{ request()->routeIs('pharmacy.suppliers.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.supplier_list') }}</a>
    @endif
    @if (auth()->user()->hasPermission('inventory.manage'))
        <a href="{{ route('pharmacy.inventory.index') }}" aria-current="{{ request()->routeIs('pharmacy.inventory.*') && !request()->routeIs('pharmacy.inventory.locations') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.inventory') }}</a>
    @endif
    @if (auth()->user()->hasPermission('branches.view'))
        <a href="{{ route('pharmacy.inventory.locations') }}" aria-current="{{ request()->routeIs('pharmacy.inventory.locations') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('branch_access.branches') }}</a>
    @endif
    @if (auth()->user()->hasPermission('daily_closing.perform'))
        <a href="{{ route('pharmacy.daily-closing.index') }}" aria-current="{{ request()->routeIs('pharmacy.daily-closing.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.daily_closing') }}</a>
    @endif
    @if (auth()->user()->hasPermission('safe.view'))
        <a href="{{ route('pharmacy.safe.index') }}" aria-current="{{ request()->routeIs('pharmacy.safe.*') ? 'page' : 'false' }}" class="rounded-lg bg-amber-50 px-3 py-2 font-bold text-amber-900">{{ __('safe.nav') }}</a>
    @endif
    @if (!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('users.manage'))
        <a href="{{ route('pharmacy.users.index') }}" aria-current="{{ request()->routeIs('pharmacy.users.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.users') }}</a>
    @endif
    @if (!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('roles.manage'))
        <a href="{{ route('pharmacy.roles.index') }}" aria-current="{{ request()->routeIs('pharmacy.roles.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.roles_permissions') }}</a>
    @endif
    @if (auth()->user()->hasPermission('reports.view'))
        <a href="{{ route('pharmacy.reports.index') }}" aria-current="{{ request()->routeIs('pharmacy.reports.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.reports') }}</a>
    @endif
    @if (!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('accounting.manage'))
        <a href="{{ route('pharmacy.accounting.index') }}" aria-current="{{ request()->routeIs('pharmacy.accounting.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.accounting') }}</a>
    @endif
    @if (!auth()->user()->branch_access_restricted && auth()->user()->hasPermission('settings.manage'))
        <a href="{{ route('pharmacy.settings.edit') }}" aria-current="{{ request()->routeIs('pharmacy.settings.*') ? 'page' : 'false' }}" class="rounded-lg px-3 py-2 font-semibold text-slate-700">{{ __('pharmacy.nav.settings') }}</a>
    @endif
</nav>
<div class="mt-3 border-t border-slate-200 pt-3">
    <label for="pharmacy-mobile-language" class="mb-2 block px-3 text-sm font-semibold text-slate-700">{{ __('pharmacy_ui.language') }}</label>
    <select id="pharmacy-mobile-language" aria-label="{{ __('pharmacy_ui.language') }}" onchange="window.location.assign(this.value)" class="w-full rounded-lg border border-slate-300 bg-white px-3 py-3 text-sm">
        @foreach (['en' => 'English', 'fa' => 'دری', 'ps' => 'پښتو'] as $locale => $label)
            <option value="{{ route('pharmacy.locale.switch', $locale) }}" @selected(app()->getLocale() === $locale)>{{ $label }}</option>
        @endforeach
    </select>
    <form method="POST" action="{{ route('pharmacy.logout') }}" class="mt-3">
        @csrf
        <button type="submit" class="w-full rounded-lg border border-red-200 bg-red-50 px-3 py-3 text-start text-sm font-bold text-red-700">{{ __('pharmacy_ui.sign_out') }}</button>
    </form>
</div>
