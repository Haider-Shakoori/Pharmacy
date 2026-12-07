@php
$phxMenu = [
    ['pharmacy.dashboard', __('pharmacy.nav.dashboard'), 'dashboard', 'blue', 'dashboard.view'],
    ['pharmacy.pos.index', __('pharmacy_ui.quick_new_sale'), 'purchase', 'green', 'pos.sell'],
    ['pharmacy.pos.invoices', __('pharmacy.nav.pos_invoices'), 'invoice', 'blue', 'pos.sell'],
    ['pharmacy.medicines.index', __('pharmacy.nav.medicines'), 'medicine', 'purple', 'medicines.manage'],
    ['pharmacy.inventory.index', __('inventory_ui.title'), 'inventory', 'orange', 'inventory.manage'],
    ['pharmacy.inventory.locations', __('branch_access.branches'), 'inventory', 'blue', 'inventory.manage'],
    ['pharmacy.labels.index', __('pharmacy.nav.medicine_labels'), 'barcode', 'purple', 'medicines.manage'],
    ['pharmacy.purchase-orders.index', __('pharmacy.nav.purchasing'), 'purchase', 'orange', 'purchases.manage'],
    ['pharmacy.customers.index', __('pharmacy.nav.customers'), 'customers', 'teal', 'customers.manage'],
    ['pharmacy.suppliers.index', __('pharmacy.nav.supplier_list'), 'supplier', 'teal', 'purchases.manage'],
    ['pharmacy.safe.index', __('safe.nav'), 'safe', 'orange', 'safe.view'],
    ['pharmacy.accounting.index', __('pharmacy.nav.accounting'), 'accounting', 'red', 'accounting.manage'],
    ['pharmacy.daily-closing.index', __('pharmacy.nav.daily_closing'), 'closing', 'orange', 'daily_closing.perform'],
    ['pharmacy.reports.index', __('pharmacy.nav.reports'), 'reports', 'blue', 'reports.view'],
    ['pharmacy.alerts.index', __('pharmacy.nav.alerts'), 'alerts', 'red', 'dashboard.view'],
    ['pharmacy.returns.index', __('pharmacy_ui.returns_title'), 'returns', 'teal', 'returns.manage'],
    ['pharmacy.users.index', __('pharmacy.nav.users'), 'users', 'blue', 'users.manage'],
    ['pharmacy.roles.index', __('pharmacy.nav.roles_permissions'), 'roles', 'purple', 'roles.manage'],
    ['pharmacy.settings.edit', __('pharmacy.nav.settings'), 'settings', 'slate', 'settings.manage'],
];
@endphp
<div class="phx-sidebar-inner">
    <div class="phx-brand">
        <a href="{{ route('pharmacy.dashboard') }}" aria-label="Darmaltoon dashboard">
            <img src="{{ asset('images/darmaltoon/wordmark.png') }}" alt="Darmaltoon" width="235" height="49">
        </a>
        <div class="phx-tagline">{{ __('pharmacy_ui.brand_tagline') }}</div>
        <button type="button" class="phx-collapse" @click="toggleSidebar()" :aria-label="compact ? @js(__('pharmacy_ui.expand_sidebar')) : @js(__('pharmacy_ui.collapse_sidebar'))"><span>◧</span><span class="dt-sidebar-copy" x-text="compact?@js(__('pharmacy_ui.expand_sidebar')):@js(__('pharmacy_ui.collapse_sidebar'))">Collapse</span></button>
    </div>
    <nav class="phx-side-nav" aria-label="Pharmacy navigation">
        @foreach($phxMenu as [$route,$label,$icon,$tone,$permission])
            @if($route && (!auth()->user()->branch_access_restricted || \App\Http\Middleware\EnforceWebBranchScope::allowsRoute($route)) && \Illuminate\Support\Facades\Route::has($route) && $permission && (auth()->user()->hasPermission($permission) || ($route === 'pharmacy.purchase-orders.index' && auth()->user()->hasAnyPermission(['purchases.approve', 'purchases.pay']))))
                @php
                    $active = request()->routeIs($route)
                        || ($route === 'pharmacy.medicines.index' && request()->routeIs('pharmacy.medicines.*', 'pharmacy.medicine-references.*'))
                        || ($route === 'pharmacy.inventory.index' && request()->routeIs('pharmacy.inventory.*') && !request()->routeIs('pharmacy.inventory.locations'))
                        || ($route === 'pharmacy.suppliers.index' && request()->routeIs('pharmacy.suppliers.*', 'pharmacy.supplier-payments.*'))
                        || ($route === 'pharmacy.purchase-orders.index' && request()->routeIs('pharmacy.purchase-*'))
                        || ($route === 'pharmacy.customers.index' && request()->routeIs('pharmacy.customers.*'))
                        || ($route === 'pharmacy.accounting.index' && request()->routeIs('pharmacy.accounting.*'))
                        || ($route === 'pharmacy.safe.index' && request()->routeIs('pharmacy.safe.*'))
                        || ($route === 'pharmacy.reports.index' && request()->routeIs('pharmacy.reports.*'))
                        || ($route === 'pharmacy.returns.index' && request()->routeIs('pharmacy.returns.*'))
                        || ($route === 'pharmacy.alerts.index' && request()->routeIs('pharmacy.alerts.*'))
                        || ($route === 'pharmacy.daily-closing.index' && request()->routeIs('pharmacy.daily-closing.*'))
                        || ($route === 'pharmacy.users.index' && request()->routeIs('pharmacy.users.*'))
                        || ($route === 'pharmacy.roles.index' && request()->routeIs('pharmacy.roles.*'))
                        || ($route === 'pharmacy.settings.edit' && request()->routeIs('pharmacy.settings.*'));
                @endphp
                <a class="phx-side-item tone-{{ $tone }}" href="{{ route($route) }}" @if($active) aria-current="page" @endif title="{{ $label }}">
                    <span class="phx-side-icon">@if($icon==='dashboard')<svg viewBox="0 0 24 24"><path d="m3 11 9-8 9 8v10h-7v-7h-4v7H3z"/></svg>@else{!! $navIcon($icon) !!}@endif</span><span class="phx-side-text dt-sidebar-copy">{{ $label }}</span>
                </a>
            @endif
        @endforeach
    </nav>
    <div class="phx-side-bottom dt-sidebar-copy"><strong>Darmaltoon</strong><small>{{ __('pharmacy_ui.built_for_afghanistan') }}</small></div>
</div>
