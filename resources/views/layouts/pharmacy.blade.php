<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ in_array(app()->getLocale(), config('pharmacy.rtl_locales'), true) ? 'rtl' : 'ltr' }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="theme-color" content="#0B82F6">
    <script>try { document.documentElement.dataset.layoutTheme = localStorage.getItem('darmaltoon.layout') === 'classic' ? 'classic' : 'glassy'; } catch (e) { document.documentElement.dataset.layoutTheme = 'glassy'; }</script>
    <title>@yield('title', __('pharmacy.product'))</title>
    @php
        $restoreDashboard = request()->routeIs('pharmacy.dashboard')
            && auth()->user()?->branch_access_mode === 'all'
            && ! auth()->user()->branch_access_restricted
            && ! app(\App\Services\Branches\WebBranchContext::class)->scoped(request());
    @endphp
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @if($restoreDashboard)
        <link rel="stylesheet" href="{{ asset('css/pharmacy-qa.css') }}">
        <link rel="stylesheet" href="{{ asset('css/pharmacy-dashboard-reference.css') }}">
        <link rel="stylesheet" href="{{ asset('css/pharmacy-workspace-reference.css') }}">
        <link rel="stylesheet" href="{{ asset('css/pharmacy-screenshot-exact.css') }}">
        <link rel="stylesheet" href="{{ asset('css/pharmacy-kpi-vivid.css') }}">
        <link rel="stylesheet" href="{{ asset('css/pharmacy-operations-review.css') }}">
    @endif
    @if(request()->routeIs('pharmacy.pos.index'))
        <link rel="stylesheet" href="{{ asset('css/pharmacy-pos-desktop.css') }}?v=20261211-reconcile">
    @elseif(request()->routeIs('pharmacy.inventory.index'))
        <link rel="stylesheet" href="{{ asset('css/pharmacy-inventory-desktop.css') }}?v=20261211-reconcile">
    @endif
    <link rel="stylesheet" href="{{ asset('css/pharmacy-shell-theme.css') }}?v=20261211-reconcile">
    @hasSection('operations_ui')
        <link rel="stylesheet" href="{{ asset('css/pharmacy-operations-ui.css') }}?v=20261224">
    @endif
</head>
<body class="@yield('body_class', 'bg-slate-50 text-slate-900 antialiased') @hasSection('fullscreen') @else dt-tenant-workspace {{ $restoreDashboard ? 'ref-page ref-dashboard-page' : 'ref-workspace-page' }} {{ request()->routeIs('pharmacy.inventory.index') ? 'ref-inventory-page' : '' }} @endif">
@hasSection('fullscreen')
    @yield('content')
@else
@php
    $layoutTenant = app(\App\Support\Tenancy\TenantContext::class)->tenant();
    $layoutSubscription = $layoutTenant->subscription()->first();
@endphp
<div class="dt-shell lg:flex" @keydown.escape.window="if(mobileNav){mobileNav=false;$refs.mobileNavButton?.focus()}if(profileOpen){profileOpen=false;$refs.profileMenuButton?.focus()}" x-data="{ mobileNav: false, compact: false, profileOpen: false, layoutTheme: 'glassy', init() { try { this.compact = localStorage.getItem('darmaltoon.sidebar.compact') === '1'; this.layoutTheme = localStorage.getItem('darmaltoon.layout') === 'classic' ? 'classic' : 'glassy' } catch(e) {} document.documentElement.dataset.layoutTheme = this.layoutTheme }, toggleSidebar() { this.compact = !this.compact; try { localStorage.setItem('darmaltoon.sidebar.compact', this.compact ? '1' : '0') } catch(e) {} }, setLayoutTheme(theme) { this.layoutTheme = theme === 'classic' ? 'classic' : 'glassy'; document.documentElement.dataset.layoutTheme = this.layoutTheme; try { localStorage.setItem('darmaltoon.layout', this.layoutTheme) } catch(e) {} } }">
    <aside id="desktopPharmacySidebar" class="dt-sidebar hidden shrink-0 border-e lg:block" :class="{ 'dt-sidebar-compact': compact }">
        @include('pharmacy.partials.sidebar')
    </aside>

    <div class="min-w-0 flex-1">
        <header class="dt-topbar sticky top-0 z-20 border-b backdrop-blur">
            @include('pharmacy.partials.topbar-screenshot')
            <div id="mobilePharmacyNav" class="dt-mobile-panel border-t border-slate-100 bg-white lg:hidden" x-show="mobileNav" x-cloak>
                @include('pharmacy.partials.mobile-nav')
            </div>
        </header>

        <main class="dt-main px-4 py-6 sm:px-6 lg:px-8 lg:py-8">
            @if ($layoutSubscription?->status?->value === 'trial')
                <div class="mb-5 flex flex-col gap-1 rounded-xl border border-sky-200 bg-sky-50 px-4 py-3 text-sm text-sky-900 sm:flex-row sm:items-center sm:justify-between">
                    <span class="font-bold">7-day hosted trial is active</span>
                    <span>Ends {{ $layoutSubscription->trial_ends_at?->format('Y-m-d H:i') }}</span>
                </div>
            @endif
            @if (session('success'))
                <div class="mb-5 rounded-xl border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-semibold text-emerald-800">{{ session('success') }}</div>
            @endif
            @yield('content')
        </main>
    </div>
</div>
@endif
@hasSection('fullscreen')
@else
<script>
document.addEventListener('keydown', function(event) {
    if (!event.ctrlKey || event.metaKey || event.shiftKey || event.key.toLowerCase() !== 'k') return;
    const active = document.activeElement;
    if (active && (['INPUT','TEXTAREA','SELECT'].includes(active.tagName) || active.isContentEditable)) return;
    const input = document.getElementById('ref-global-search');
    if (input) { event.preventDefault(); input.focus(); }
});
</script>
@endif
</body>
</html>
