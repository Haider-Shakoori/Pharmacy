<div class="phx-topbar-inner">
    <div class="phx-topbar-search">
        <button type="button" x-ref="mobileNavButton" class="phx-mobile-menu lg:hidden" @click="mobileNav=!mobileNav" :aria-expanded="mobileNav.toString()" aria-controls="mobilePharmacyNav" aria-label="{{ __('pharmacy_ui.toggle_menu') }}">☰</button>
        @if(auth()->user()->hasPermission('medicines.manage'))
            <form method="GET" action="{{ route('pharmacy.medicines.index') }}" class="phx-search" role="search">
                <svg viewBox="0 0 24 24" aria-hidden="true"><circle cx="10" cy="10" r="7"/><path d="m15 15 6 6"/></svg>
                <input id="ref-global-search" type="search" name="search" autocomplete="off" placeholder="{{ __('pharmacy_ui.search_medicines') }}..." aria-label="{{ __('pharmacy_ui.search_medicines') }}">
                <kbd>Ctrl+K</kbd>
            </form>
        @endif
    </div>
    <div class="phx-tenant" title="{{ $layoutTenant->name }}">
        <span class="phx-topbar-tenant-icon">⌂</span><span class="phx-tenant-text"><strong>{{ $layoutTenant->name }}</strong><small>{{ $layoutTenant->slug }}</small></span>
    </div>
    <div class="phx-language"><span>🌐</span><select aria-label="{{ __('pharmacy_ui.language') }}" onchange="window.location.assign(this.value)">
        @foreach(['en'=>'English','fa'=>'دری','ps'=>'پښتو'] as $locale=>$label)
            <option value="{{ route('pharmacy.locale.switch', $locale) }}" @selected(app()->getLocale()===$locale)>{{ $label }}</option>
        @endforeach
    </select></div>
    @if(auth()->user()->hasPermission('dashboard.view') && auth()->user()->branch_access_mode === 'all' && ! auth()->user()->branch_access_restricted)
    <a class="phx-notifications" href="{{ route('pharmacy.alerts.index') }}" aria-label="{{ __('pharmacy_ui.alerts_notifications') }}">
        <svg viewBox="0 0 24 24"><path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9M10 21h4"/></svg>
        @if(($alerts['counts']['total'] ?? 0)>0)<span class="phx-notification-count">{{ min(99, $alerts['counts']['total']) }}</span>@endif
    </a>
    @endif
    <div class="phx-connectivity" x-data="{ online: navigator.onLine }" @online.window="online=true" @offline.window="online=false">
        <strong><i :class="online?'phx-connected':'phx-disconnected'"></i><span x-text="online?@js(__('pharmacy_ui.online')):@js(__('pharmacy_ui.offline'))">Online</span></strong>
        <small>{{ __('pharmacy_ui.browser_connection') }}</small>
    </div>
    <div class="phx-license-status">
        <strong><span>✺</span> {{ ucfirst($layoutSubscription?->status?->value ?? __('pharmacy_ui.no_license')) }}</strong>
        <small>@if($layoutSubscription?->status?->value==='trial'){{ __('pharmacy_ui.trial_until') }} {{ $layoutSubscription?->trial_ends_at?->format('d M Y') ?? '—' }}@elseif($layoutSubscription?->ends_at){{ __('pharmacy_ui.valid_until') }} {{ $layoutSubscription->ends_at->format('d M Y') }}@else {{ __('pharmacy_ui.subscription_status') }} @endif</small>
    </div>
    <div class="phx-theme-controls">
        <a href="{{ route('pharmacy.branches.workspace') }}" class="dt-action">{{ __('branches.workspace') }}</a>
        <select class="dt-layout-select" x-model="layoutTheme" @change="setLayoutTheme($event.target.value)" aria-label="{{ __('pharmacy.layout') }}" title="{{ __('pharmacy.layout') }}">
            <option value="classic">{{ __('pharmacy.layout_classic') }}</option>
            <option value="glassy">{{ __('pharmacy.layout_glassy') }}</option>
        </select>
    </div>
    <div class="phx-profile" @click.outside="profileOpen=false">
        <button type="button" @click="profileOpen=!profileOpen" :aria-expanded="profileOpen.toString()" aria-controls="dtProfileMenu" x-ref="profileMenuButton" class="phx-profile-button">
            <span class="phx-profile-avatar">{{ mb_strtoupper(mb_substr(auth()->user()->name,0,1)) }}</span>
            <span class="phx-profile-text"><strong>{{ auth()->user()->name }}</strong><small>{{ __('pharmacy_ui.pharmacy_user') }}</small></span>
        </button>
        <div id="dtProfileMenu" x-cloak x-show="profileOpen" x-transition class="dt-profile-menu absolute end-0 mt-2 w-52 overflow-hidden rounded-xl border border-slate-200 bg-white p-2 shadow-xl">
            @if(auth()->user()->hasPermission('settings.manage'))<a href="{{ route('pharmacy.settings.edit') }}" class="block rounded-lg px-3 py-2.5 text-sm font-semibold">{{ __('pharmacy.nav.settings') }}</a>@endif
            <form method="POST" action="{{ route('pharmacy.logout') }}">@csrf<button class="w-full rounded-lg px-3 py-2.5 text-start text-sm font-bold text-red-600">{{ __('pharmacy_ui.sign_out') }}</button></form>
        </div>
    </div>
    <form method="POST" action="{{ route('pharmacy.logout') }}" class="phx-logout">@csrf<button type="submit" title="{{ __('pharmacy_ui.sign_out') }}" aria-label="{{ __('pharmacy_ui.sign_out') }}"><svg viewBox="0 0 24 24"><path d="M14 4h6v16h-6M10 8l4 4-4 4M14 12H3"/></svg></button></form>
</div>
