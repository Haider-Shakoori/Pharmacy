@extends('layouts.pharmacy')

@section('title', __('pharmacy_ui.pos_title').' — '.__('pharmacy.product'))
@section('fullscreen', '1')
@section('body_class', 'dt-pos-body ref-page ref-dashboard-page text-slate-900 antialiased')

@section('content')
<style>
.dt-rx-review{display:block;padding:16px!important;margin-top:16px;border:1px solid #e8c68f!important;border-radius:14px;background:#fffcf5!important;color:#493416;max-height:none!important}
.dt-rx-review>header{display:flex!important;position:static!important;align-items:flex-start!important;gap:11px;padding:0!important;background:transparent!important;border:0!important}
.dt-rx-mark{flex:none;display:grid;place-items:center;width:37px;height:37px;border-radius:10px;font-size:15px;font-weight:800;background:#ffedcb;color:#9a5809}
.dt-rx-review h3{margin:0;font-size:15px;font-weight:800;color:#70420e}.dt-rx-review header p{margin:4px 0 0;font-size:12px;line-height:1.5;color:#775e3c}
.dt-rx-medicines{display:flex;flex-wrap:wrap;align-items:center;gap:6px;margin:12px 0;font-size:11px}.dt-rx-medicines>span:first-child{font-weight:700}.dt-rx-item{border-radius:6px;background:#fff1d8;padding:4px 7px;font-weight:600}
.dt-rx-review .dt-rx-fields{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px}.dt-rx-fields label{display:flex;flex-direction:column;gap:5px;font-size:12px;font-weight:700}.dt-rx-fields input{width:100%;min-width:0;padding:9px!important;border:1px solid #dcc9a9!important;background:white!important;border-radius:8px;font-size:13px}
.dt-rx-review .dt-rx-confirm{display:flex!important;align-items:flex-start;gap:9px;padding-top:12px;font-size:12px;line-height:1.5;font-weight:600}.dt-rx-confirm input[type=checkbox]{width:18px!important;height:18px!important;flex:none;margin:1px 0 0!important;accent-color:#a36517}
.dt-rx-alert{background:#fff0e8;color:#9a3412;border-radius:8px;padding:10px;font-size:12px;font-weight:600;margin:8px 0}
@media(max-width:600px){.dt-rx-review .dt-rx-fields{grid-template-columns:minmax(0,1fr)}}
</style>
<style>
body.dt-pos-body .dt-pos-root.pos-shell{display:block!important;grid-template-columns:none!important;width:100%;height:100dvh;overflow:hidden}
body.dt-pos-body .dt-pos-root .pos-workspace{width:100%!important;max-width:none!important;margin-inline:0!important;min-width:0;height:100%;display:flex;flex-direction:column}
.dt-pos-root .pos-content{display:grid!important;grid-template-columns:minmax(0,1fr) minmax(340px,28%);min-height:0;flex:1;overflow:hidden}
.dt-pos-root .pos-left{min-width:0;min-height:0;display:flex;flex-direction:column}
.dt-pos-root .pos-cart-scroll{flex:1;min-height:0;overflow-y:auto}
.dt-pos-root .pos-results{max-height:none!important;overflow:visible!important}
.dt-medicine-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(min(158px,100%),1fr));gap:10px;padding:12px}
.dt-medicine-card{display:flex;flex-direction:column;gap:5px;min-width:0;min-height:150px;text-align:start;padding:12px;border:1px solid #dce4ec;border-radius:13px;background:var(--dt-surface,#fff);color:inherit;box-shadow:0 2px 7px #1c35500a;transition:border-color .15s,box-shadow .15s}
.dt-medicine-card:hover,.dt-medicine-card:focus-visible{border-color:var(--dt-primary,#316bff);box-shadow:0 4px 12px #1c35501a;outline:none}
.dt-medicine-card:disabled{opacity:.6;cursor:not-allowed}
.dt-medicine-top,.dt-medicine-bottom{display:flex;align-items:center;justify-content:space-between;gap:8px}
.dt-medicine-top small,.dt-medicine-detail{font-size:11px;opacity:.76;overflow:hidden;text-overflow:ellipsis}
.dt-medicine-icon,.dt-add-icon{display:grid;place-items:center;border-radius:9px;background:var(--dt-primary-soft,#e6eeff);color:var(--dt-primary,#316bff);width:34px;height:34px;flex:none}
.dt-add-icon{font-size:22px;font-weight:700}
.dt-medicine-name{font-size:14px;line-height:1.3;overflow-wrap:anywhere}
.dt-stock-count{font-size:11px;opacity:.85}
.dt-medicine-bottom{margin-top:auto;padding-top:5px;font-size:15px;color:var(--dt-primary,#316bff)}
.dt-pos-root .dt-pos-checkout-rail{display:flex!important;flex-direction:column;min-height:0;overflow:hidden!important;padding:10px;gap:8px}
.dt-pos-rail-scroll{flex:1;min-height:0;overflow-y:auto;display:flex;flex-direction:column;gap:8px}
.dt-pos-rail-footer{flex:none;max-height:48%;overflow-y:auto;display:flex;flex-direction:column;gap:7px}
.dt-pos-root .dt-pos-checkout-rail .pos-cart-panel{min-height:0!important;margin:0}
.dt-pos-root .dt-pos-checkout-rail .pos-cart-empty{padding:16px!important;min-height:0!important}
.dt-pos-root .dt-pos-checkout-rail .pos-cart-line-grid{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr) 28px!important;gap:6px}
.dt-pos-root .dt-pos-checkout-rail .pos-line-name{grid-column:1/-1;min-width:0}
.dt-pos-root .dt-pos-checkout-rail .pos-cart-line-grid>label:last-of-type{grid-column:1/3}
.dt-pos-root .dt-pos-checkout-rail .pos-cart-line-grid>.pos-remove-line{grid-column:3;grid-row:3;align-self:end}
.dt-pos-root .dt-pos-checkout-rail .pos-batch-row{flex-wrap:wrap;gap:5px}
.dt-held-panel header,.dt-held-row{display:flex;justify-content:space-between;align-items:center;gap:8px}
.dt-held-row{width:100%;padding:10px 5px;border-top:1px solid #e2e8f0;text-align:start;font-size:12px}
.dt-held-row span{min-width:0}.dt-held-row small{display:block;opacity:.75;font-size:10px}
.dt-held-row:disabled{opacity:.55;cursor:not-allowed}.dt-held-empty,.dt-held-active{font-size:12px;padding:6px 0}
.dt-pos-history summary{cursor:pointer;font-weight:600;font-size:12px;padding:8px}
@media(max-width:800px){.dt-pos-root .pos-content{grid-template-columns:minmax(0,1fr)!important;grid-template-rows:minmax(0,1fr) minmax(0,44%)}.dt-pos-root .dt-pos-checkout-rail{border-top:1px solid #dce4ec}.dt-pos-rail-footer{max-height:60%}.dt-medicine-grid{grid-template-columns:repeat(auto-fill,minmax(min(130px,100%),1fr))}}
/* Isolate the grid workspace from the shared classic POS rules. */
body.dt-pos-body .dt-pos-root .pos-topbar{display:flex!important;position:relative!important;inset:auto!important;flex:0 0 auto;min-height:56px;height:auto;padding:8px 14px;z-index:2}
body.dt-pos-body .dt-pos-root .pos-content{flex:1 1 0;min-height:0;grid-template-columns:minmax(0,1fr) minmax(330px,29%);align-items:stretch}
body.dt-pos-body .dt-pos-root .pos-left{overflow:hidden}
body.dt-pos-body .dt-pos-root .pos-cart-scroll{min-height:0;overflow-y:auto!important;overscroll-behavior:contain;padding:12px}
body.dt-pos-body .dt-pos-root .dt-pos-checkout-rail{min-height:0;min-width:0;overflow:hidden!important;background:#edf3fd;gap:10px;box-sizing:border-box}
.dt-pos-root .dt-pos-rail-scroll{display:flex;flex:1 1 0;min-height:0;overflow:auto;overscroll-behavior:contain;gap:8px;padding-bottom:2px}
.dt-pos-root .dt-pos-rail-scroll>section,.dt-pos-root .dt-pos-rail-scroll>details,.dt-pos-root .dt-rail-tabs{flex:0 0 auto!important;min-width:0;position:relative;box-sizing:border-box}
body.dt-pos-body .dt-pos-root .pos-cart-panel{height:auto!important;max-height:none!important;min-height:0!important;flex-shrink:0!important;overflow:visible!important;padding:12px!important;background:#fff;border:1px solid #dce6f4;border-radius:13px}
body.dt-pos-body .dt-pos-root .pos-cart-lines{height:auto!important;max-height:none!important;overflow:visible!important;margin-top:4px}
body.dt-pos-body .dt-pos-root .pos-cart-line{position:relative!important;min-width:0;display:block;overflow:visible!important;padding:11px 0!important;border-top:1px solid #e2e8f0}
.dt-rail-tabs{display:flex;gap:4px;padding:4px;background:#e2eaf7;border-radius:11px;position:sticky!important;top:0;z-index:3}
.dt-rail-tabs button{flex:1;display:flex;justify-content:center;align-items:center;gap:6px;min-height:38px;border-radius:8px;font-weight:700;font-size:12px;color:#475569}
.dt-rail-tabs button.is-active{background:white;color:#2058cb;box-shadow:0 1px 4px #243b6420}.dt-rail-tabs button span,.dt-count{border-radius:20px;background:#e5edff;padding:2px 7px;color:#2058cb;font-size:11px}
.dt-cart-line-title,.dt-cart-line-controls{display:flex;align-items:center;justify-content:space-between;gap:10px;min-width:0}
.dt-cart-line-title .pos-line-name{flex:1;min-width:0;overflow-wrap:anywhere}.dt-cart-line-title .pos-line-name strong{font-size:13px;color:#172b4d}
.dt-remove{flex:none;display:grid;place-items:center;border:1px solid #f3d9da;border-radius:8px;width:32px;height:32px;color:#b42318;background:#fff7f7;font-size:20px}
.dt-cart-line-controls{margin-top:9px}.dt-cart-line-controls .pos-quantity-stepper{flex:0 1 155px;min-width:0;margin:0}
.dt-cart-line-controls .pos-quantity-stepper button{min-width:36px!important;min-height:36px!important;width:36px;height:36px;font-size:19px}
.dt-cart-line-controls .pos-quantity-stepper input{min-width:0!important;max-width:70px;height:36px;min-height:36px!important;border:1px solid #d4e0f2;border-radius:7px;background:white;text-align:center;font-size:13px;font-weight:700;appearance:textfield}
.dt-cart-price{text-align:end;white-space:nowrap}.dt-cart-price small{display:block;color:#64748b;font-size:10px}.dt-cart-price strong{display:block;color:#1b4eb7;font-size:14px;font-weight:800}
.dt-line-details{margin-top:8px;font-size:11px;color:#536782}.dt-line-details summary,.dt-extra summary,.dt-adjust-total summary{cursor:pointer;font-weight:700;font-size:12px;color:#35527a;padding:5px 0}
.dt-line-fields{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1fr);gap:8px;padding:8px 0}
.dt-line-fields input[type=number]{width:100%;border:1px solid #d4e0f2;padding:7px;border-radius:7px}.dt-line-fields label{font-size:11px;color:#64748b}
body.dt-pos-body .dt-pos-root .pos-right-card{border:1px solid #dce6f4;border-radius:13px;background:white}
.dt-pos-root .dt-pos-rail-footer{flex:0 0 auto;max-height:none;min-height:0;overflow:visible;gap:8px}
body.dt-pos-body .dt-pos-root .pos-totals{padding:10px 12px}.dt-pos-root .pos-totals>div{margin-bottom:5px!important}.dt-pos-root .pos-totals .pos-grand-total{margin:6px 0 0!important;padding-top:8px!important}
.dt-adjust-total{border-top:1px solid #e2e8f0;margin-top:5px;padding:3px 0}
.dt-checkout-actions{display:flex;gap:8px;flex:0 0 auto}.dt-checkout-actions .pos-pay-primary{flex:1;min-width:0;width:auto;min-height:52px!important;font-size:13px!important}
.dt-hold-action{flex:0 0 auto;border:1px solid #c6d7f5;background:#fff;border-radius:11px;color:#214d99;padding:0 12px;font-size:12px;font-weight:800}.dt-hold-action small{display:block;font-size:10px;opacity:.7}.dt-hold-action:disabled{opacity:.45}
.dt-grid-heading{display:flex;align-items:center;justify-content:space-between;gap:10px}.dt-search-indicator{font-size:10px;font-weight:600;text-transform:none}
.dt-grid-empty{padding:26px;background:#fff;border-radius:12px;border:1px solid #dce6f4;color:#64748b;text-align:center}
.dt-medicine-card{min-height:140px}.dt-medicine-bottom{gap:5px}.dt-medicine-bottom>strong{margin-inline-end:auto}.dt-added-count{font-size:11px;font-weight:800;background:#e4edff;padding:3px 6px;border-radius:6px}
@media(max-width:800px){body.dt-pos-body .dt-pos-root .pos-content{grid-template-columns:minmax(0,1fr)!important;grid-template-rows:minmax(0,1fr) minmax(0,50%)}body.dt-pos-body .dt-pos-root .pos-topbar{flex-wrap:wrap}.dt-pos-root .dt-pos-rail-footer{max-height:none}}
</style>
<style>
body.dt-pos-body .dt-pos-root .pos-cart-scroll{background:#f2f6fc}
.dt-pos-root .pos-results{border:0;background:transparent;box-shadow:none}
.dt-pos-root .dt-grid-heading{border:0;background:transparent;color:#233c63;padding:10px 6px 12px;font-size:13px;letter-spacing:.01em;text-transform:none}
.dt-medicine-grid{grid-template-columns:repeat(auto-fill,minmax(min(170px,100%),1fr));gap:11px;padding:0 3px 12px}
.dt-medicine-card{position:relative;min-height:158px;gap:7px;padding:12px 13px;border-radius:14px;background:#fff;border:1px solid #dfe7f2;box-shadow:0 2px 5px #223b6410;overflow:hidden}
.dt-medicine-card:hover:not(:disabled){transform:translateY(-1px);border-color:#8baeff;box-shadow:0 6px 16px #204eaa17}
.dt-medicine-card:focus-visible{outline:2px solid #316bff;outline-offset:2px}
.dt-medicine-card.dt-card-selected{border-color:#80a6ff;box-shadow:inset 0 0 0 1px #dbe7ff}
.dt-medicine-card.dt-card-rx:before{content:"";position:absolute;inset-block-start:0;inset-inline-start:0;width:3px;height:100%;background:#dba34a}
.dt-medicine-top{gap:7px;align-items:flex-start}.dt-medicine-icon{width:35px;height:35px;border-radius:11px;background:#eaf1ff;color:#3567cf}.dt-card-rx .dt-medicine-icon{background:#fff1db;color:#9a621c}
.dt-card-meta{min-width:0;display:flex;flex-direction:column;align-items:flex-end;gap:3px}.dt-card-meta small{max-width:100%;font-size:9px;white-space:nowrap;text-overflow:ellipsis;overflow:hidden;color:#71809a;opacity:1}
.dt-rx-badge{display:inline-flex;align-items:center;justify-content:center;min-width:29px;padding:2px 6px;border-radius:6px;background:#fff0d5;color:#92570c;border:1px solid #f4d7a4;font-weight:800;font-size:10px;line-height:1.3}
.dt-medicine-name{font-size:14px;line-height:1.25;font-weight:800;color:#182e4e;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden;min-height:17px}
.dt-medicine-detail{font-size:11px;line-height:1.35;color:#63738c;opacity:1;display:-webkit-box;-webkit-line-clamp:2;-webkit-box-orient:vertical;overflow:hidden}
.dt-card-stock{display:flex;align-items:center;gap:5px;color:#42614f;font-size:11px}.dt-stock-dot{width:6px;height:6px;flex:none;border-radius:50%;background:#32956c}.dt-stock-dot.is-low{background:#d9952f}
.dt-medicine-bottom{margin-top:auto;border-top:1px solid #edf0f5;padding-top:8px;gap:5px;align-items:center}.dt-price-stack{min-width:0;flex:1;display:flex;flex-direction:column;gap:1px;color:#2059ce}.dt-price-stack small{font-size:9px;font-weight:700;color:#75839b;line-height:1}.dt-price-stack strong{font-size:15px;font-weight:850;line-height:1.15;overflow-wrap:anywhere}
.dt-add-icon{flex:none;width:34px;height:34px;background:#316bff;color:#fff;border-radius:10px;box-shadow:0 2px 5px #316bff24}.dt-added-count{flex:none;background:#e6eeff;color:#2453a6;font-size:10px}
@media(max-width:800px){.dt-medicine-grid{grid-template-columns:repeat(auto-fill,minmax(min(145px,100%),1fr));gap:8px}}
</style>
<style>
.dt-pos-root .pos-search-input-wrap{position:relative;min-width:0}.dt-pos-root .pos-search-input-wrap input{position:relative;z-index:1;min-width:0;pointer-events:auto!important;padding-inline-end:42px!important}
.dt-pos-root .pos-search-input-wrap>svg{pointer-events:none}
.dt-clear-search{position:absolute;inset-inline-end:9px;top:50%;transform:translateY(-50%);z-index:3;display:grid;place-items:center;width:28px;height:28px;border-radius:8px;background:#edf3ff;color:#365585;font-size:20px;line-height:1}
.dt-medicine-grid{grid-template-columns:repeat(auto-fill,minmax(min(145px,100%),1fr));gap:10px}
.dt-medicine-card{min-height:138px;padding:10px 11px;gap:4px;border-radius:12px}
.dt-medicine-icon{width:29px;height:29px;border-radius:9px}
.dt-medicine-top{align-items:center;min-height:29px;margin-bottom:3px}
.dt-medicine-name{font-size:14px;font-weight:750;line-height:1.25;min-height:18px}
.dt-medicine-detail{font-size:11px;min-height:14px;white-space:nowrap;display:block;text-overflow:ellipsis}
.dt-card-stock{font-size:11px;margin:2px 0 3px}
.dt-medicine-bottom{padding-top:7px}.dt-price-stack{flex-direction:row;align-items:baseline;flex-wrap:wrap;gap:3px}
.dt-price-stack strong{font-size:15px}.dt-price-stack small{font-size:9px}
.dt-add-icon{width:30px;height:30px;border-radius:8px;font-size:20px}
@media(max-width:800px){.dt-medicine-grid{grid-template-columns:repeat(auto-fill,minmax(min(130px,100%),1fr))}}
</style>
<div class="dt-shell dt-pos-root pos-shell" x-data="pharmacyPos()" x-init="$nextTick(() => { $refs.search?.focus(); if(browseEnabled)search(false); loadHeld() })"
     @keydown.window.f1.prevent="$refs.search?.focus()"
     @keydown.window.f2.prevent="$refs.customer?.focus()"
     @keydown.window.ctrl.enter.prevent="openPayment()"
     @keydown.window.f4.prevent="openPayment()"
     @keydown.window.f7.prevent="holdInvoice()"
     @keydown.window.f9.prevent="openPayment()"
     @keydown.window.escape="if(paymentOpen){paymentOpen=false}else{error=''}">
    <div class="pos-workspace">
        <header class="pos-topbar">
            <div class="pos-identity">
                <div class="pos-rx">Rx</div>
                <div class="pos-identity-copy"><strong>{{ app(\App\Support\Tenancy\TenantContext::class)->tenant()->name }}</strong><small>{{ __('pharmacy_ui.pos_subtitle') }}</small></div>
            </div>
            <div class="pos-toolbar">
                <button type="button" class="pos-toolbar-btn" @click="holdInvoice()" :disabled="busy || !cart.length || checkoutKey || paymentOpen">{{ __('pos_held.hold') }} (F7)</button>
                <button type="button" class="pos-toolbar-btn" @click="openPayment()" :disabled="busy || !cart.length || hasShortage">{{ __('pharmacy_ui.pos_pay') }} (F9)</button>
                <select x-model="location" @change="clearCart(true)" :disabled="busy || cart.length > 0 || heldId !== null" aria-label="{{ __('pharmacy_ui.pos_stock_location') }}" class="pos-stock-select">
                    @foreach ($locations as $stockLocation)
                        <option value="{{ $stockLocation->id }}">{{ $stockLocation->name }}</option>
                    @endforeach
                </select>
                <button type="button" class="pos-toolbar-btn" @click="refreshRecent()" :disabled="recentBusy" x-text="recentBusy?@js(__('pharmacy_ui.pos_refreshing')):@js(__('pharmacy_ui.pos_refresh'))">{{ __('pharmacy_ui.pos_refresh') }}</button>
                <button type="button" class="pos-toolbar-btn pos-fullscreen-btn" @click="toggleFullscreen()"><svg viewBox="0 0 24 24"><path d="M4 9V4h5M15 4h5v5M20 15v5h-5M9 20H4v-5"/></svg> {{ __('pharmacy_ui.pos_full_screen') }}</button>
                <a href="{{ route('pharmacy.dashboard') }}" class="pos-exit-btn">{{ __('pharmacy_ui.pos_exit') }}</a>
            </div>
        </header>
        @php($layoutTenant = app(\App\Support\Tenancy\TenantContext::class)->tenant())
        @includeIf('pharmacy.partials.workflow-bar')

        @if ($locations->isEmpty())
            <div class="pos-empty-location" role="alert">{{ __('pharmacy_ui.pos_no_location') }}</div>
        @else
        <div class="pos-content">
            <main class="pos-left">
                <section class="pos-search-zone" aria-label="{{ __('pharmacy_ui.pos_medicine_search') }}">
                    <div class="pos-search-row">
                        <div class="pos-search-input-wrap">
                            <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg>
                            <input x-ref="search" x-model="query" @input="queueSearch($event.target.value)" @keydown.enter.prevent="submitSearch()" autocomplete="off" aria-label="{{ __('pharmacy_ui.pos_search_label') }}" placeholder="{{ __('pharmacy_ui.pos_search_placeholder') }}">
                            <button type="button" x-show="query.length" x-cloak class="dt-clear-search" @click="resetSearch()" aria-label="{{ __('pos_rx.clear_search') }}">×</button>
                        </div>
                        <button type="button" class="pos-search-button" @click="submitSearch()" :disabled="busy || !location">
                            <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg> {{ __('pharmacy_ui.pos_search') }}
                        </button>
                    </div>
                    <div class="pos-search-help"><span>{{ __('pharmacy_ui.pos_search_help') }}</span><span class="pos-shortcuts"><kbd>F1</kbd> {{ __('pharmacy_ui.pos_search') }} <kbd>F2</kbd> {{ __('pharmacy_ui.pos_customer') }} <kbd>F7</kbd> {{ __('pos_held.hold') }} <kbd>F9</kbd> {{ __('pharmacy_ui.pos_pay') }}</span></div>
                    <p x-show="error" x-cloak x-text="error" role="alert" aria-live="assertive" class="pos-error"></p>
                    <template x-for="(warning,index) in warnings" :key="index">
                        <div class="pos-stock-warning" role="alert" :data-severity="['expired','recalled'].includes(warning.status)?'danger':'warning'">
                            <span aria-hidden="true">⚠</span>
                            <div><strong x-text="warning.medicine+' — '+(i18n['blocked_'+warning.status]||i18n.blocked_unavailable)"></strong>
                                <small x-text="i18n.blocked_next"></small>
                                @if(auth()->user()->hasPermission('inventory.manage'))
                                    <a class="mt-2 inline-block font-bold underline" :href="@js(route('pharmacy.inventory.index'))+'?search='+encodeURIComponent(warning.medicine)">{{ __('pharmacy_ui.pos_view_inventory') }} →</a>
                                @endif
                            </div>
                        </div>
                    </template>
                </section>

                <div class="pos-cart-scroll" x-ref="catalogScroll">
                    <div x-show="searching && !results.length" x-cloak role="status" class="pos-searching">{{ __('pharmacy_ui.pos_searching') }}</div>
                    <div x-show="!searching && !results.length && !error && !warnings.length && page===1" x-cloak class="dt-grid-empty">{{ __('pharmacy_ui.pos_no_match') }}</div>
                    <section x-show="results.length || (browseEnabled && page > 1)" x-cloak class="pos-results">
                        <div class="pos-results-title dt-grid-heading"><div><span x-show="query.trim()">{{ __('pharmacy_ui.pos_search_results') }}</span><span x-show="!query.trim()">{{ __('settings.available_medicines') }}</span> <span class="dt-count" x-text="results.length"></span></div><span x-show="searching" x-cloak role="status" class="dt-search-indicator">{{ __('pharmacy_ui.pos_searching') }}</span></div>
                        <div class="dt-medicine-grid">
                            <template x-for="item in results" :key="item.id">
                                <button type="button" class="dt-medicine-card" :class="{'dt-card-rx':item.prescription_required,'dt-card-selected':cartQuantity(item.id)>0}" @click="add(item)" :disabled="busy || searching || checkoutKey || remaining(item)<1">
                                    <span class="dt-medicine-top">
                                        <span class="dt-medicine-icon" aria-hidden="true"><svg viewBox="0 0 24 24" width="19" height="19" fill="none" stroke="currentColor" stroke-width="1.8"><rect x="7" y="3" width="10" height="18" rx="5" transform="rotate(45 12 12)"/><path d="m8.5 8.5 7 7"/></svg></span>
                                        <span x-show="item.prescription_required" class="dt-rx-badge" title="{{ __('pharmacy_ui.pos_prescription_required') }}">Rx</span>
                                    </span>
                                    <strong class="dt-medicine-name" x-text="item.name" :title="[item.name,item.strength,item.generic_name,item.code].filter(Boolean).join(' · ')"></strong>
                                    <span class="dt-medicine-detail" x-text="item.strength || item.sale_unit"></span>
                                    <span class="dt-card-stock"><span class="dt-stock-dot" :class="remaining(item)<=5?'is-low':''"></span><small x-text="moneyQuantity(remaining(item))+' '+@js(__('pos_rx.available'))"></small></span>
                                    <span class="dt-medicine-bottom"><span class="dt-price-stack"><strong x-text="priceRange(item)"></strong><small>AFN</small></span><span class="dt-added-count" x-show="cartQuantity(item.id)>0" :title="@js(__('pos_rx.added'))" x-text="moneyQuantity(cartQuantity(item.id))"></span><span class="dt-add-icon" aria-hidden="true">+</span></span>
                                </button>
                            </template>
                        </div>
                        <div x-show="browseEnabled && (page > 1 || hasMore)" class="flex justify-between gap-3 p-3">
                            <button type="button" :disabled="page <= 1 || searching" @click="changePage(page - 1)">{{ __('settings.previous_page') }}</button>
                            <button type="button" :disabled="!hasMore || searching" @click="changePage(page + 1)">{{ __('settings.next_page') }}</button>
                        </div>
                    </section>

                </div>
            </main>

            <aside class="pos-right dt-pos-checkout-rail">
                <div class="dt-pos-rail-scroll">
                    <div class="dt-rail-tabs" role="group" aria-label="{{ __('pharmacy_ui.pos_cart') }}">
                        <button type="button" :class="railTab==='cart'?'is-active':''" :aria-pressed="railTab==='cart'" @click="railTab='cart'">{{ __('pharmacy_ui.pos_cart') }} <span x-text="cart.length"></span></button>
                        <button type="button" :class="railTab==='held'?'is-active':''" :aria-pressed="railTab==='held'" @click="railTab='held'">{{ __('pos_held.title') }} <span x-text="held.length"></span></button>
                    </div>
                    <section class="pos-cart-panel" x-show="railTab==='cart'" x-cloak>
                        <header class="pos-cart-header">
                            <div><h1>{{ __('pharmacy_ui.pos_cart') }}</h1><small x-text="cart.length+' '+@js(__('pharmacy_ui.pos_item_lines'))"></small></div>
                            <button type="button" x-show="cart.length" x-cloak @click="abandonCart()" :disabled="busy || checkoutKey" class="pos-clear-cart">{{ __('pharmacy_ui.pos_clear_cart') }}</button>
                        </header>
                        <div x-show="cart.length===0" class="pos-cart-empty">
                            <span class="pos-empty-cart-icon"><svg viewBox="0 0 24 24"><path d="M3 4h2l2.2 11h11.5L21 8H6M9 20h.01M18 20h.01"/></svg></span>
                            <p>{{ __('pharmacy_ui.pos_empty_cart') }}</p>
                        </div>
                        <div x-show="cart.length>0" x-cloak class="pos-cart-lines">
                            <template x-for="(item,index) in cart" :key="item.id">
                                <div class="pos-cart-line">
                                    <div class="dt-cart-line-title">
                                        <div class="pos-line-name"><strong x-text="item.name + (item.strength ? ' · '+item.strength : '')"></strong><small x-text="item.code+' · '+item.sale_unit+' · '+@js(__('pharmacy_ui.pos_available'))+' '+item.available"></small><small x-show="item.prescription_required" class="pos-rx-required">{{ __('pharmacy_ui.pos_prescription_required') }}</small></div>
                                        <button type="button" @click="removeLine(index)" :disabled="busy || checkoutKey" class="dt-remove" aria-label="{{ __('pharmacy_ui.pos_remove_item') }}">×</button>
                                    </div>
                                    <div class="dt-cart-line-controls">
                                        <span class="pos-quantity-stepper">
                                            <button type="button" @click="stepQuantity(item,-1)" :disabled="busy || checkoutKey" aria-label="{{ __('pharmacy_ui.pos_decrease_qty') }}">−</button>
                                            <input type="number" min="0.0001" step="0.0001" x-model.number="item.quantity" @input="fillCash()" :disabled="busy || checkoutKey" aria-label="{{ __('pharmacy_ui.pos_qty') }}">
                                            <button type="button" @click="stepQuantity(item,1)" :disabled="busy || checkoutKey || Number(item.quantity)>=Number(item.available)" aria-label="{{ __('pharmacy_ui.pos_increase_qty') }}">+</button>
                                        </span>
                                        <div class="dt-cart-price"><small x-text="'AFN '+money(item.override_price?item.unit_price:standardAverage(item))+' / '+item.sale_unit"></small><strong x-text="'AFN '+money(lineTotal(item))"></strong></div>
                                    </div>
                                    <details class="dt-line-details">
                                        <summary>{{ __('pharmacy_ui.pos_price') }} · {{ __('pharmacy_ui.pos_discount') }} · FEFO</summary>
                                        <div class="dt-line-fields">
                                            <div class="pos-price-cell"><label>{{ __('pharmacy_ui.pos_price') }}</label><strong x-show="!item.override_price" x-text="money(standardAverage(item))"></strong><input x-show="item.override_price" type="number" min="0" step="0.01" x-model.number="item.unit_price" @input="fillCash()" :disabled="busy || checkoutKey"><label x-show="canPriceOverride" class="pos-override"><input type="checkbox" x-model="item.override_price" @change="prepareOverride(item)" :disabled="busy || checkoutKey"> {{ __('pharmacy_ui.pos_override') }}</label></div>
                                            <label>{{ __('pharmacy_ui.pos_discount') }}<input type="number" min="0" step="0.01" x-model.number="item.discount_amount" @input="fillCash()" :disabled="busy || checkoutKey || !canDiscount"></label>
                                        </div>
                                        <div class="pos-batch-row"><span><b>{{ __('pharmacy_ui.pos_fefo_batches') }}</b> <span x-text="batchPlan(item)"></span></span></div>
                                    </details>
                                    <p x-show="Number(item.quantity)>Number(item.available)" class="pos-error">{{ __('pharmacy_ui.pos_shortage') }}</p>
                                </div>
                            </template>
                        </div>
                    </section>
                <section class="pos-right-card pos-customer-card" x-show="railTab==='cart'" x-cloak>
                    <h2>{{ __('pharmacy_ui.pos_customer') }}</h2>
                    <select x-model="customerId" @change="walkInTotal=null; walkInReason=''; fillCash()" x-ref="customer" aria-label="{{ __('pharmacy_ui.pos_customer') }}">
                        <option value="">{{ __('pharmacy_ui.pos_walk_in') }}</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                        @endforeach
                    </select>
                    <small>{{ __('pharmacy_ui.pos_walk_in_help') }} <a href="{{ route('pharmacy.customers.create') }}">{{ __('pharmacy_ui.pos_new') }}</a></small>
                </section>










                <details x-show="railTab==='cart' && allowWalkInOverride && !customerId && cart.length" x-cloak class="pos-right-card dt-adjust-total" :open="adjustedTotal ? true : undefined"><summary>{{ __('settings.walk_in_total') }}</summary><div class="space-y-2 py-2">
                        <label class="block text-xs font-bold">{{ __('settings.walk_in_total') }}<input type="number" step="0.01" :min="baseTotal" x-model.number="walkInTotal" @input="fillCash()" class="mt-1 w-full rounded-lg border p-2"></label>
                        <p class="text-xs">{{ __('settings.walk_in_total_help') }}</p>
                        <input x-show="adjustedTotal" x-model="walkInReason" maxlength="160" placeholder="{{ __('settings.walk_in_total_reason') }}" class="w-full rounded-lg border p-2">
                        <button type="button" @click="walkInTotal=null; walkInReason=''; fillCash()">{{ __('settings.walk_in_total_reset') }}</button>
                    </div></details>
                <details class="pos-right-card pos-notes dt-extra" x-show="railTab==='cart'" x-cloak>
                    <summary>{{ __('pharmacy_ui.pos_sale_notes') }}</summary>
                    <textarea x-model="saleNotes" maxlength="1000" rows="2" aria-label="{{ __('pharmacy_ui.pos_sale_notes') }}"></textarea>
                </details>
                    <section class="pos-right-card dt-held-panel" x-show="railTab==='held'" x-cloak>
                        <header><h2>{{ __('pos_held.title') }} (<span x-text="held.length"></span>)</h2><button type="button" @click="loadHeld()" :disabled="busy">{{ __('pharmacy_ui.pos_refresh') }}</button></header>
                        <p x-show="heldId" class="dt-held-active">{{ __('pos_held.resumed') }}</p>
                        <p x-show="!held.length" class="dt-held-empty">{{ __('pos_held.empty') }}</p>
                        <template x-for="draft in held" :key="draft.id">
                            <button type="button" class="dt-held-row" :disabled="busy || cart.length > 0 || checkoutKey" @click="resumeInvoice(draft)">
                                <span><strong x-text="draft.customer || @js(__('pharmacy_ui.pos_walk_in'))"></strong><small x-text="draft.count+' '+@js(__('pharmacy_ui.pos_item_lines'))+' · '+draft.updated_at"></small></span>
                                <strong x-text="'AFN '+money(draft.total)"></strong>
                            </button>
                        </template>
                    </section>
                    <details class="dt-pos-history" x-show="railTab==='held'" x-cloak><summary>{{ __('pharmacy_ui.pos_recent_invoices') }}</summary>
                <section class="pos-right-card pos-recent">
                    <header><h2>{{ __('pharmacy_ui.pos_recent_invoices') }}</h2><button type="button" @click="refreshRecent()" :disabled="recentBusy">{{ __('pharmacy_ui.pos_refresh') }}</button></header>
                    <div class="pos-recent-scroll"><table><thead><tr><th>{{ __('pharmacy_ui.pos_invoice') }}</th><th>{{ __('pharmacy_ui.pos_total') }}</th><th>{{ __('pharmacy_ui.pos_status') }}</th></tr></thead><tbody class="pos-recent-table-body" x-ref="recentRows">
                    @forelse ($recentSales as $sale)
                        <tr><td><a href="{{ route('pharmacy.pos.receipt', $sale) }}" title="{{ __('pharmacy_ui.pos_open_receipt') }}">{{ $sale->sale_number }}</a></td><td>{{ number_format((float)$sale->grand_total, 2) }}</td><td><span class="pos-invoice-status">{{ $sale->payment_status }}</span></td></tr>
                    @empty
                        <tr><td colspan="3" class="pos-no-invoices">{{ __('pharmacy_ui.pos_no_invoices') }}</td></tr>
                    @endforelse
                    </tbody></table></div>
                    <a class="pos-view-invoices" href="{{ route('pharmacy.pos.invoices') }}">{{ __('pharmacy_ui.pos_view_invoices') }}</a>
                </section>
                    </details>
                </div>
                <div class="dt-pos-rail-footer">
                <section class="pos-right-card pos-totals">
                    <div><span>{{ __('pharmacy_ui.pos_subtotal') }}</span><strong x-text="'AFN '+money(subtotal)"></strong></div>
                    <div><span>{{ __('pharmacy_ui.pos_discount') }}</span><strong x-text="'AFN '+money(discountTotal)"></strong></div>
                    <div class="pos-grand-total"><b>{{ __('pharmacy_ui.pos_total') }}</b><strong x-text="'AFN '+money(grandTotal)"></strong></div>
                </section>
                <div class="dt-checkout-actions"><button type="button" class="dt-hold-action" @click="holdInvoice()" :disabled="busy || !cart.length || checkoutKey || paymentOpen">{{ __('pos_held.hold') }} <small>F7</small></button><button type="button" class="pos-pay-primary" @click="openPayment()" :disabled="busy || !cart.length || hasShortage"><span>{{ __('pharmacy_ui.pos_pay') }}</span><span><small>F9</small> <strong x-text="'AFN '+money(grandTotal)"></strong></span></button></div>
                </div>
            </aside>
        </div>
        @endif
    </div>

    <div class="pos-modal-backdrop" x-show="paymentOpen" x-cloak @click.self="paymentOpen=false" role="presentation">
        <section class="pos-payment-modal" role="dialog" aria-modal="true" aria-labelledby="pos-payment-heading" @keydown.escape.stop="paymentOpen=false">
            <header><div><h2 id="pos-payment-heading">{{ __('pharmacy_ui.pos_complete_payment') }}</h2><p x-text="@js(__('pharmacy_ui.pos_total_due'))+' AFN '+money(grandTotal)"></p></div><button type="button" @click="paymentOpen=false" aria-label="{{ __('pharmacy_ui.pos_close_payment') }}">×</button></header>
            <div class="pos-modal-body">
                <div x-show="showProfitInCheckout" class="pos-modal-summary"><span>{{ __('branch_access.estimated_cost') }} <b x-text="'AFN '+money(estimatedCost)"></b></span><span class="pos-modal-total">{{ __('branch_access.estimated_profit') }} <b x-text="'AFN '+money(estimatedProfit)"></b></span></div>
                <div class="pos-modal-summary"><span>{{ __('pharmacy_ui.pos_subtotal') }} <b x-text="'AFN '+money(subtotal)"></b></span><span>{{ __('pharmacy_ui.pos_discount') }} <b x-text="'AFN '+money(discountTotal)"></b></span><span class="pos-modal-total">{{ __('pharmacy_ui.pos_total') }} <b x-text="'AFN '+money(grandTotal)"></b></span></div>
                <div class="pos-modal-payment-head"><h3>{{ __('pharmacy_ui.pos_payment_methods') }}</h3><button type="button" @click="payments.push({method:'cash',amount:0,reference:''})" :disabled="payments.length>=10">{{ __('pharmacy_ui.pos_split_payment') }}</button></div>
                @if($allowCreditSales)<p class="mt-2 text-xs text-slate-500">{{ __('settings.credit_sales_help') }}</p>@endif
                <template x-for="(payment,index) in payments" :key="index">
                    <div class="pos-payment-row">
                        <label>{{ __('pharmacy_ui.pos_method') }}<select x-model="payment.method" @change="fillCash()"><option value="cash">{{ __('pharmacy_ui.pos_cash') }}</option><option value="bank">{{ __('pharmacy_ui.pos_bank') }}</option><option value="mobile">{{ __('pharmacy_ui.pos_mobile') }}</option>@if($allowCreditSales)<option value="credit">{{ __('pharmacy_ui.pos_credit') }}</option>@endif</select></label>
                        <label>{{ __('pharmacy_ui.pos_amount') }}<input type="number" min="0" step="0.01" x-model.number="payment.amount"></label>
                        <label>{{ __('pharmacy_ui.pos_reference') }}<input type="text" maxlength="160" x-model="payment.reference" placeholder="{{ __('pharmacy_ui.pos_optional') }}"></label>
                        <button type="button" @click="payments.splice(index,1)" :disabled="payments.length===1" aria-label="{{ __('pharmacy_ui.pos_remove_payment') }}">×</button>
                    </div>
                </template>
                <button type="button" class="pos-fill-cash" @click="fillCash(true)">{{ __('pharmacy_ui.pos_fill_cash') }}</button><label class="pos-print-receipt"><input type="checkbox" x-model="printReceipt"> Print receipt after payment</label>
                <section x-show="requiresPrescription" x-cloak class="pos-prescription dt-rx-review" aria-labelledby="rx-review-heading">
                    <header><span class="dt-rx-mark">Rx</span><div><h3 id="rx-review-heading">{{ __('pos_rx.heading') }}</h3><p>{{ __('pos_rx.help') }}</p></div></header>
                    <div class="dt-rx-medicines"><span>{{ __('pos_rx.rx_items') }}</span><template x-for="item in cart.filter(x=>x.prescription_required)" :key="item.id"><span class="dt-rx-item" x-text="item.name+' × '+item.quantity"></span></template></div>
                    <p x-show="!canReviewPrescription" class="dt-rx-alert" role="alert">{{ __('pos_rx.pharmacist_required') }}</p>
                    <div class="dt-rx-fields">
                        <label>{{ __('pharmacy_ui.pos_prescription_ref') }} *<input x-model.trim="prescriptionReference" @input="prescriptionReviewed=false" maxlength="120" :disabled="!canReviewPrescription" autocomplete="off"></label>
                        <label>{{ __('pharmacy_ui.pos_prescriber') }} *<input x-model.trim="prescriberName" @input="prescriptionReviewed=false" maxlength="160" :disabled="!canReviewPrescription" autocomplete="off"></label>
                        <label>{{ __('pos_rx.date_required') }} *<input x-model="prescriptionDate" @change="prescriptionReviewed=false" type="date" :max="todayDate" :disabled="!canReviewPrescription"></label>
                    </div>
                    <label class="dt-rx-confirm"><input type="checkbox" x-model="prescriptionReviewed" :disabled="!canReviewPrescription || !rxFieldsComplete"> <span>{{ __('pos_rx.review_label') }}</span></label>
                </section>
                <p x-show="error" x-text="error" role="alert" class="pos-error"></p>
            </div>
            <footer><button type="button" @click="paymentOpen=false">{{ __('pharmacy_ui.cancel') }}</button><button type="button" @click="checkout()" :disabled="busy || !cart.length || hasShortage || !rxReady"><span x-show="!busy" x-text="@js(__('pharmacy_ui.pos_complete_sale'))+' · AFN '+money(grandTotal)"></span><span x-show="busy">{{ __('pharmacy_ui.pos_processing') }}</span></button></footer>
        </section>
    </div>
</div>

<script>
function pharmacyPos() {
    return {
        location: @js((string) ($locations->first()?->id ?? '')),
        browseEnabled: @js($showAvailableMedicines), page: 1, hasMore: false, searchSequence: 0, searchTimer: null,
        allowWalkInOverride: @js($allowWalkInTotalOverride && auth()->user()->hasPermission('pos.price_override')), walkInTotal: null, walkInReason: '',
        showProfitInCheckout: @js($showProfitInCheckout),
        customerId: '', query: '', results: [], warnings: [], cart: [], compact: false, mobileNav: false, paymentOpen: false, saleNotes: '', recentBusy: false,
        payments: [{method:'cash',amount:0,reference:''}], printReceipt: false,
        prescriptionReference: '', prescriberName: '', prescriptionDate: '', prescriptionReviewed: false,
        canReviewPrescription: @js(\App\Services\Sales\WebPrescriptionReview::canReview(auth()->user())),
        todayDate: @js(today()->toDateString()),
        get rxFieldsComplete(){return !!this.prescriptionReference.trim() && !!this.prescriberName.trim() && !!this.prescriptionDate && this.prescriptionDate<=this.todayDate},
        get rxReady(){return !this.requiresPrescription || (this.canReviewPrescription && this.rxFieldsComplete && this.prescriptionReviewed)},
        canPriceOverride: @js(auth()->user()->hasPermission('pos.price_override')),
        canDiscount: @js(auth()->user()->hasPermission('pos.discount')),
        railTab: 'cart',
        busy: false, searching: false, error: '', checkoutKey: null,
        held: [], heldId: null, heldVersion: 0, pendingHoldId: null,
        heldBase: @js(route('pharmacy.pos.held.index')),
        async heldRequest(url, method='GET', payload=null) {
            const response=await fetch(url,{method,credentials:'same-origin',cache:'no-store',headers:{Accept:'application/json','Content-Type':'application/json','X-CSRF-TOKEN':@js(csrf_token())},...(payload?{body:JSON.stringify(payload)}:{})});
            const data=await response.json();
            if(!response.ok)throw new Error(Object.values(data.errors||{}).flat()[0]||data.message||@js(__('pos_held.failed')));
            return data;
        },
        async loadHeld(){try{const data=await this.heldRequest(this.heldBase);this.held=data.data||[]}catch(e){this.error=e.message}},
        draftPayload(){return {stock_location_id:this.location,customer_id:this.customerId||null,notes:this.saleNotes||null,
            walk_in_total:this.adjustedTotal?this.walkInTotal:null,walk_in_total_reason:this.adjustedTotal?this.walkInReason:null,
            prescription_reference:this.prescriptionReference||null,prescriber_name:this.prescriberName||null,prescription_date:this.prescriptionDate||null,
            lines:this.cart.map(x=>({medicine_id:x.id,quantity:x.quantity,unit_price:x.override_price?x.unit_price:null,override_price:!!x.override_price,discount_amount:x.discount_amount||0})),
            estimated_total:Number(this.grandTotal.toFixed(4))}},
        async holdInvoice(){
            if(this.busy||!this.cart.length||this.checkoutKey||this.paymentOpen)return;
            if(this.payments.some(p=>p.method!=='cash'&&Number(p.amount)>0)){this.error=@js(__('pos_held.unpaid_only'));return}
            this.busy=true;this.error='';
            try{
                if(!this.pendingHoldId)this.pendingHoldId=this.heldId||crypto.randomUUID();
                await this.heldRequest(this.heldBase,'POST',{id:this.pendingHoldId,version:this.heldVersion,...this.draftPayload()});
                this.clearCart();this.customerId='';this.railTab='held';await this.loadHeld();
            }catch(e){this.error=e.message}finally{this.busy=false}
        },
        async resumeInvoice(draft){
            if(this.busy||this.cart.length||this.checkoutKey)return;
            this.busy=true;this.error='';
            try{
                const data=await this.heldRequest(this.heldBase+'/'+encodeURIComponent(draft.id));
                const d=data.draft;
                const changedLocation=this.location!==d.stock_location_id;
                this.location=d.stock_location_id;this.customerId=d.customer_id||'';this.cart=data.cart;this.railTab='cart';
                this.saleNotes=d.notes||'';this.prescriptionReference=d.prescription_reference||'';this.prescriberName=d.prescriber_name||'';this.prescriptionDate=d.prescription_date||'';this.prescriptionReviewed=false;
                this.walkInTotal=d.walk_in_total??null;this.walkInReason=d.walk_in_total_reason||'';
                this.heldId=data.id;this.heldVersion=data.version;this.pendingHoldId=null;this.payments=[{method:'cash',amount:0,reference:''}];this.fillCash();
                if(changedLocation){clearTimeout(this.searchTimer);this.searchTimer=null;this.query='';this.results=[];this.page=1;await this.search(false)}
            }catch(e){this.error=e.message}finally{this.busy=false}
        },
        abandonCart(){if(this.checkoutKey||this.busy)return;if(this.heldId&&!confirm(@js(__('pos_held.abandon'))))return;this.clearCart();this.customerId=''},
        i18n: @js([
            'no_match' => __('pharmacy_ui.pos_no_match'),
            'search_failed' => __('pharmacy_ui.pos_search_failed'),
            'checkout_failed' => __('pharmacy_ui.pos_checkout_failed'),
            'network_failed' => __('pharmacy_ui.pos_network_failed'),
            'invalid_qty' => __('pharmacy_ui.pos_invalid_qty'),
            'required_rx' => __('pharmacy_ui.pos_required_rx'),
            'stock_error' => __('pharmacy_ui.pos_stock_error'),
            'blocked_expired' => __('pharmacy_ui.pos_blocked_expired'),
            'blocked_recalled' => __('pharmacy_ui.pos_blocked_recalled'),
            'blocked_quarantined' => __('pharmacy_ui.pos_blocked_quarantined'),
            'blocked_damaged' => __('pharmacy_ui.pos_blocked_damaged'),
            'blocked_unavailable' => __('pharmacy_ui.pos_blocked_unavailable'),
            'blocked_next' => __('pharmacy_ui.pos_blocked_next'),
            'refresh_failed' => __('pharmacy_ui.pos_refresh_failed'),
            'no_eligible_batch' => __('pharmacy_ui.pos_no_eligible_batch'),
            'unbatched' => __('pharmacy_ui.pos_unbatched'),
            'short' => __('pharmacy_ui.pos_short'),
            'exp' => __('pharmacy_ui.pos_exp'),
        ]),
        get subtotal(){ return this.cart.reduce((t,i)=>t+this.lineSubtotal(i),0) },
        get discountTotal(){ return this.cart.reduce((t,i)=>t+(Number(i.discount_amount)||0),0) },
        get baseTotal(){ return Math.max(0,this.subtotal-this.discountTotal) },
        get adjustedTotal(){ return this.allowWalkInOverride && !this.customerId && this.walkInTotal !== null && this.walkInTotal !== '' },
        get grandTotal(){ return this.adjustedTotal ? Number(this.walkInTotal) : this.baseTotal },
        get estimatedCost(){return this.cart.reduce((t,i)=>t+(Number(i.quantity)||0)*this.costFor(i),0)},
        get estimatedProfit(){return Math.max(0,this.grandTotal-this.estimatedCost)},
        costFor(i){let q=Number(i.quantity)||0,t=0;for(const b of(i.batches||[])){if(q<=0)break;const n=Math.min(q,Number(b.available)||0);t+=n*(Number(b.purchase_cost)||0);q-=n}return t/(Number(i.quantity)||1)},
        get requiresPrescription(){ return this.cart.some(i=>i.prescription_required) },
        get hasShortage(){ return this.cart.some(i=>Number(i.quantity||0)>Number(i.available||0)) },
        toggleSidebar(){ this.compact=!this.compact; },
        openPayment(){ if(this.busy || !this.cart.length || this.hasShortage)return; if(this.adjustedTotal && (!this.walkInReason.trim() || this.grandTotal < this.baseTotal-0.00005)){this.railTab='cart';this.error=@js(__('settings.walk_in_total_help'));this.$nextTick(()=>{const el=this.$root.querySelector('.dt-adjust-total');if(el){el.open=true;el.scrollIntoView({block:'nearest'})}});return} this.error=''; this.prescriptionReviewed=false; this.paymentOpen=true; },
        async refreshRecent(){
            if(this.recentBusy)return;
            this.recentBusy=true;
            try{
                const response=await fetch(window.location.pathname,{headers:{Accept:'text/html'},cache:'no-store'});
                if(!response.ok)throw new Error('Refresh failed');
                const parsed=new DOMParser().parseFromString(await response.text(),'text/html');
                const rows=parsed.querySelector('.pos-recent-table-body');
                if(!rows || !this.$refs.recentRows)throw new Error('Invoices unavailable');
                this.$refs.recentRows.innerHTML=rows.innerHTML;
            }catch(e){this.error=this.i18n.refresh_failed}
            finally{this.recentBusy=false}
        },
        money(v){ return Number(v||0).toLocaleString(undefined,{minimumFractionDigits:2,maximumFractionDigits:2}) },
        priceRange(item){ const min=Number(item.price_min??item.price??0), max=Number(item.price_max??item.price??0); return min===max?this.money(min):this.money(min)+'–'+this.money(max) },
        standardLineTotal(item){ let remaining=Number(item.quantity)||0,total=0; for(const batch of (item.batches||[])){if(remaining<=0)break;const take=Math.min(remaining,Number(batch.available)||0);total+=take*(Number(batch.sale_price)||0);remaining-=take} return total },
        standardAverage(item){ const q=Number(item.quantity)||0; return q>0?this.standardLineTotal(item)/q:0 },
        lineSubtotal(item){ return item.override_price?(Number(item.quantity)||0)*(Number(item.unit_price)||0):this.standardLineTotal(item) },
        lineTotal(item){ return Math.max(0,this.lineSubtotal(item)-(Number(item.discount_amount)||0)) },
        batchPlan(item){ let remaining=Number(item.quantity)||0, parts=[]; for(const batch of (item.batches||[])){if(remaining<=0)break;const take=Math.min(remaining,Number(batch.available)||0);if(take>0){parts.push((batch.batch_number||this.i18n.unbatched)+': '+take+' × '+this.money(batch.sale_price)+(batch.expires_at?' · '+this.i18n.exp+' '+batch.expires_at:''));remaining-=take}} if(remaining>0)parts.push(this.i18n.short+' '+remaining); return parts.join(' | ')||this.i18n.no_eligible_batch },
        prepareOverride(item){ if(item.override_price)item.unit_price=Number(this.standardAverage(item).toFixed(2)); this.fillCash() },
        cartQuantity(id){return Number(this.cart.find(v=>v.id===id)?.quantity)||0},
        remaining(item){return Math.max(0,Number(item.available||0)-this.cartQuantity(item.id))},
        moneyQuantity(v){return Number(v||0).toLocaleString(undefined,{maximumFractionDigits:4})},
        removeLine(index){if(this.busy||this.checkoutKey)return;this.cart.splice(index,1);this.fillCash()},
        stepQuantity(item,delta){if(this.busy||this.checkoutKey)return;const value=Math.max(0.0001,Math.round((Number(item.quantity||0)+delta)*10000)/10000);if(value>Number(item.available)){this.error=this.i18n.stock_error;return}item.quantity=value;this.fillCash()},
        clearCart(reloadCatalog=false){ this.heldId=null; this.heldVersion=0; this.pendingHoldId=null; this.walkInTotal=null; this.walkInReason=''; this.cart=[]; this.prescriptionReference=''; this.prescriberName=''; this.prescriptionDate=''; this.prescriptionReviewed=false; this.payments=[{method:'cash',amount:0,reference:''}]; this.error=''; this.checkoutKey=null; this.paymentOpen=false; this.saleNotes='';this.railTab='cart'; if(reloadCatalog){clearTimeout(this.searchTimer);this.searchTimer=null;++this.searchSequence;this.searching=false;this.page=1;this.hasMore=false;this.results=[];this.warnings=[];this.query='';if(this.browseEnabled)this.search(false)} },
        async changePage(page){await this.search(false,page);this.$refs.catalogScroll?.scrollTo({top:0})},
        queueSearch(value){
            this.query=String(value ?? '');
            clearTimeout(this.searchTimer);
            ++this.searchSequence;
            this.searching=true;
            this.searchTimer=setTimeout(()=>{this.searchTimer=null;this.search(false)},250);
        },
        submitSearch(){
            clearTimeout(this.searchTimer);this.searchTimer=null;
            this.query=this.$refs.search?.value ?? this.query;
            return this.search(true);
        },
        resetSearch(){
            clearTimeout(this.searchTimer);this.searchTimer=null;this.query='';
            this.search(false);this.$nextTick(()=>this.$refs.search?.focus());
        },
        async search(autoAdd=true,page=1){
            const sequence=++this.searchSequence, term=this.query.trim(), location=this.location;
            this.error='';
            if((!term&&!this.browseEnabled)||!location){this.searching=false;this.results=[];this.warnings=[];return}
            const url=@js(route('pharmacy.pos.search'))+'?'+new URLSearchParams({q:term,location,page});
            this.searching=true;this.warnings=[];
            try{
                const response=await fetch(url,{headers:{Accept:'application/json'},credentials:'same-origin',cache:'no-store'});
                const data=await response.json();
                if(sequence!==this.searchSequence||this.query.trim()!==term||this.location!==location)return;
                if(!response.ok){this.error=data.message||this.i18n.search_failed;return}
                this.results=data.data||[];this.warnings=data.warnings||[];this.page=page;this.hasMore=!!data.has_more;
                if(page===1)this.$refs.catalogScroll?.scrollTo({top:0});
                const exact=this.results.filter(x=>[x.barcode,x.code].some(v=>v && String(v).toLowerCase()===term.toLowerCase()));
                if(autoAdd&&term&&exact.length===1)this.add(exact[0]);
                else if(term&&!this.results.length&&!this.warnings.length)this.error=this.i18n.no_match;
            }catch(e){if(sequence===this.searchSequence)this.error=this.i18n.search_failed}
            finally{if(sequence===this.searchSequence)this.searching=false}
        },
        add(item){
            if(this.busy||this.checkoutKey)return;
            const existing=this.cart.find(v=>v.id===item.id);
            if(Number(existing?.quantity||0)+1>Number(item.available)){this.error=this.i18n.stock_error;return}
            if(existing){existing.quantity=Number(existing.quantity)+1}else{this.cart.push({...item,quantity:1,unit_price:Number(item.price||0),override_price:false,discount_amount:0})}
            this.railTab='cart';this.error='';this.fillCash();
            this.$nextTick(()=>{this.$refs.search?.focus();this.$refs.search?.select()});
        },
        fillCash(force=false){ if(this.payments.length===1&&this.payments[0].method==='cash'&&(force||true))this.payments[0].amount=Number(this.grandTotal.toFixed(2)) },
        async toggleFullscreen(){ try{ if(!document.fullscreenElement)await document.documentElement.requestFullscreen(); else await document.exitFullscreen() }catch(e){} },
        async checkout(){
            if (this.busy) return;
            this.error='';
            if(this.hasShortage){this.error=this.i18n.stock_error;return}
            if(!this.rxReady){this.error=!this.canReviewPrescription?@js(__('pos_rx.pharmacist_required')):@js(__('pos_rx.review_required'));return}
            if(this.cart.some(i=>Number(i.quantity||0)<=0)){this.error=this.i18n.invalid_qty;return}
            if(this.adjustedTotal && (!this.walkInReason.trim() || this.grandTotal < this.baseTotal-0.00005)){this.error=@js(__('settings.walk_in_total_help'));return}
            this.busy=true;
            if (!this.checkoutKey) this.checkoutKey=this.heldId?'held:'+this.heldId:crypto.randomUUID();
            window.DarmaltoonWebSales?.markPending(this.checkoutKey);
            const payload={
                stock_location_id:this.location,
                notes:this.saleNotes.trim()||null,
                customer_id:this.customerId||null,
                walk_in_total:this.adjustedTotal?this.walkInTotal:null,
                walk_in_total_reason:this.adjustedTotal?this.walkInReason:null,
                prescription_reference:this.prescriptionReference||null,
                prescriber_name:this.prescriberName||null,
                prescription_date:this.requiresPrescription?this.prescriptionDate:null,
                prescription_reviewed:this.requiresPrescription && this.prescriptionReviewed,
                idempotency_key:this.checkoutKey,
                lines:this.cart.map(x=>({medicine_id:x.id,quantity:x.quantity,unit_price:x.override_price?x.unit_price:null,override_price:!!x.override_price,discount_amount:x.discount_amount||0})),
                payments:this.payments
            };
            try{
                if(this.heldId)payload.held_version=this.heldVersion;
                const checkoutUrl=this.heldId?this.heldBase+'/'+encodeURIComponent(this.heldId)+'/checkout':@js(route('pharmacy.pos.store'));
                const r=await fetch(checkoutUrl,{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':@js(csrf_token())},body:JSON.stringify(payload)});
                const j=await r.json();
                if(!r.ok){this.error=Object.values(j.errors||{}).flat()[0]||j.message||this.i18n.checkout_failed;
                    if(r.status>=400&&r.status<500){window.DarmaltoonWebSales?.markConfirmed(this.checkoutKey);if(r.status===422)this.checkoutKey=null}
                    else window.DarmaltoonWebSales?.markFailed();
                    return}
                if (typeof BroadcastChannel !== 'undefined') {
                    const updates = new BroadcastChannel('darmaltoon-pharmacy-updates');
                    updates.postMessage({type:'sale.completed'});
                    updates.close();
                }
                window.DarmaltoonWebSales?.markConfirmed(this.checkoutKey);
                window.location=this.printReceipt ? j.receipt_url : @js(route('pharmacy.pos.index'))
            }catch(e){this.error=this.i18n.network_failed;window.DarmaltoonWebSales?.markFailed()}
            finally{this.busy=false}
        }
    }
}
</script>
@endsection
