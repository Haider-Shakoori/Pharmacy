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
<div class="dt-shell dt-pos-root pos-shell" x-data="pharmacyPos()" x-init="$nextTick(() => { $refs.search?.focus(); if(browseEnabled)search(false) })"
     @keydown.window.f1.prevent="$refs.search?.focus()"
     @keydown.window.f2.prevent="$refs.customer?.focus()"
     @keydown.window.ctrl.enter.prevent="openPayment()"
     @keydown.window.f4.prevent="openPayment()"
     @keydown.window.escape="if(paymentOpen){paymentOpen=false}else{results=[];error=''}">
    <aside id="desktopPharmacySidebar" class="dt-sidebar pos-sidebar" :class="{'dt-sidebar-compact':compact,'is-mobile-open':mobileNav}">
        @include('pharmacy.partials.sidebar')
    </aside>
    <div x-show="mobileNav" x-cloak @click="mobileNav=false" class="pos-mobile-scrim"></div>

    <div class="pos-workspace">
        <header class="pos-topbar">
            <div class="pos-identity">
                <button type="button" class="pos-mobile-toggle" @click="mobileNav=!mobileNav" aria-label="{{ __('pharmacy_ui.pos_toggle_nav') }}">☰</button>
                <div class="pos-rx">Rx</div>
                <div class="pos-identity-copy"><strong>{{ app(\App\Support\Tenancy\TenantContext::class)->tenant()->name }}</strong><small>{{ __('pharmacy_ui.pos_subtitle') }}</small></div>
            </div>
            <div class="pos-toolbar">
                <select x-model="location" @change="clearCart()" aria-label="{{ __('pharmacy_ui.pos_stock_location') }}" class="pos-stock-select">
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
                            <input x-ref="search" x-model="query" @input.debounce.300ms="if(browseEnabled)search(false)" @keydown.enter.prevent="search()" autocomplete="off" aria-label="{{ __('pharmacy_ui.pos_search_label') }}" placeholder="{{ __('pharmacy_ui.pos_search_placeholder') }}">
                            <span class="pos-scanner-status">{{ __('pharmacy_ui.pos_scanner_ready') }}</span>
                        </div>
                        <button type="button" class="pos-search-button" @click="search()" :disabled="searching || (!browseEnabled && !query.trim())">
                            <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="7"/><path d="m16 16 5 5"/></svg> {{ __('pharmacy_ui.pos_search') }}
                        </button>
                    </div>
                    <div class="pos-search-help"><span>{{ __('pharmacy_ui.pos_search_help') }}</span><span class="pos-shortcuts"><kbd>F1</kbd> {{ __('pharmacy_ui.pos_search') }} <kbd>F2</kbd> {{ __('pharmacy_ui.pos_customer') }} <kbd>F4</kbd> {{ __('pharmacy_ui.pos_pay') }}</span></div>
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

                <div class="pos-cart-scroll">
                    <div x-show="searching" x-cloak role="status" class="pos-searching">{{ __('pharmacy_ui.pos_searching') }}</div>
                    <section x-show="results.length || (browseEnabled && page > 1)" x-cloak class="pos-results">
                        <div class="pos-results-title"><span x-show="!browseEnabled || query.trim()">{{ __('pharmacy_ui.pos_search_results') }}</span><span x-show="browseEnabled && !query.trim()">{{ __('settings.available_medicines') }}</span></div>
                        <template x-for="item in results" :key="item.id">
                            <button type="button" @click="add(item)" class="pos-result">
                                <span><strong x-text="item.name + (item.strength ? ' · '+item.strength : '')"></strong><small x-text="(item.generic_name || '—')+' · '+item.code+' · '+@js(__('pharmacy_ui.pos_stock'))+' '+item.available+' · '+item.batches.length+' '+@js(__('pharmacy_ui.pos_batches'))"></small></span>
                                <span class="pos-result-price"><strong x-text="priceRange(item)"></strong><small>AFN / {{ __('pharmacy_ui.pos_unit') }}</small></span>
                            </button>
                        </template>
                        <div x-show="browseEnabled && (page > 1 || hasMore)" class="flex justify-between gap-3 p-3">
                            <button type="button" :disabled="page <= 1 || searching" @click="search(false, page - 1)">{{ __('settings.previous_page') }}</button>
                            <button type="button" :disabled="!hasMore || searching" @click="search(false, page + 1)">{{ __('settings.next_page') }}</button>
                        </div>
                    </section>

                    <section class="pos-cart-panel">
                        <header class="pos-cart-header">
                            <div><h1>{{ __('pharmacy_ui.pos_cart') }}</h1><small x-text="cart.length+' '+@js(__('pharmacy_ui.pos_item_lines'))"></small></div>
                            <button type="button" x-show="cart.length" x-cloak @click="clearCart()" class="pos-clear-cart">{{ __('pharmacy_ui.pos_clear_cart') }}</button>
                        </header>
                        <div x-show="cart.length===0" class="pos-cart-empty">
                            <span class="pos-empty-cart-icon"><svg viewBox="0 0 24 24"><path d="M3 4h2l2.2 11h11.5L21 8H6M9 20h.01M18 20h.01"/></svg></span>
                            <p>{{ __('pharmacy_ui.pos_empty_cart') }}</p>
                        </div>
                        <div x-show="cart.length>0" x-cloak class="pos-cart-lines">
                            <template x-for="(item,index) in cart" :key="item.id">
                                <div class="pos-cart-line">
                                    <div class="pos-cart-line-grid">
                                        <div class="pos-line-name"><strong x-text="item.name + (item.strength ? ' · '+item.strength : '')"></strong><small x-text="item.code+' · '+item.sale_unit+' · '+@js(__('pharmacy_ui.pos_available'))+' '+item.available"></small><small x-show="item.prescription_required" class="pos-rx-required">{{ __('pharmacy_ui.pos_prescription_required') }}</small></div>
                                        <label>{{ __('pharmacy_ui.pos_qty') }}
                                            <span class="pos-quantity-stepper">
                                                <button type="button" @click="item.quantity=Math.max(1,Number(item.quantity||1)-1);fillCash()" aria-label="{{ __('pharmacy_ui.pos_decrease_qty') }}">−</button>
                                                <input type="number" min="0.0001" step="0.0001" x-model.number="item.quantity" @input="fillCash()">
                                                <button type="button" @click="item.quantity=Number(item.quantity||0)+1;fillCash()" aria-label="{{ __('pharmacy_ui.pos_increase_qty') }}">+</button>
                                            </span>
                                        </label>
                                        <div class="pos-price-cell"><label>{{ __('pharmacy_ui.pos_price') }}</label><strong x-show="!item.override_price" x-text="money(standardAverage(item))"></strong><input x-show="item.override_price" type="number" min="0" step="0.01" x-model.number="item.unit_price" @input="fillCash()"><label x-show="canPriceOverride" class="pos-override"><input type="checkbox" x-model="item.override_price" @change="prepareOverride(item)"> {{ __('pharmacy_ui.pos_override') }}</label></div>
                                        <label>{{ __('pharmacy_ui.pos_discount') }}<input type="number" min="0" step="0.01" x-model.number="item.discount_amount" @input="fillCash()"></label>
                                        <button type="button" @click="cart.splice(index,1);fillCash()" class="pos-remove-line" aria-label="{{ __('pharmacy_ui.pos_remove_item') }}">×</button>
                                    </div>
                                    <div class="pos-batch-row"><span><b>{{ __('pharmacy_ui.pos_fefo_batches') }}</b> <span x-text="batchPlan(item)"></span></span><strong x-text="'AFN '+money(lineTotal(item))"></strong></div>
                                    <p x-show="Number(item.quantity)>Number(item.available)" class="pos-error">{{ __('pharmacy_ui.pos_shortage') }}</p>
                                </div>
                            </template>
                        </div>
                    </section>
                </div>
            </main>

            <aside class="pos-right">
                <section class="pos-right-card pos-customer-card">
                    <h2>{{ __('pharmacy_ui.pos_customer') }}</h2>
                    <select x-model="customerId" @change="walkInTotal=null; walkInReason=''; fillCash()" x-ref="customer" aria-label="{{ __('pharmacy_ui.pos_customer') }}">
                        <option value="">{{ __('pharmacy_ui.pos_walk_in') }}</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}">{{ $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                        @endforeach
                    </select>
                    <small>{{ __('pharmacy_ui.pos_walk_in_help') }} <a href="{{ route('pharmacy.customers.create') }}">{{ __('pharmacy_ui.pos_new') }}</a></small>
                </section>

                <section class="pos-right-card pos-totals">
                    <div><span>{{ __('pharmacy_ui.pos_subtotal') }}</span><strong x-text="'AFN '+money(subtotal)"></strong></div>
                    <div><span>{{ __('pharmacy_ui.pos_discount') }}</span><strong x-text="'AFN '+money(discountTotal)"></strong></div>
                    <section x-show="allowWalkInOverride && !customerId && cart.length" x-cloak class="space-y-2 py-2">
                        <label class="block text-xs font-bold">{{ __('settings.walk_in_total') }}<input type="number" step="0.01" :min="baseTotal" x-model.number="walkInTotal" @input="fillCash()" class="mt-1 w-full rounded-lg border p-2"></label>
                        <p class="text-xs">{{ __('settings.walk_in_total_help') }}</p>
                        <input x-show="adjustedTotal" x-model="walkInReason" maxlength="160" placeholder="{{ __('settings.walk_in_total_reason') }}" class="w-full rounded-lg border p-2">
                        <button type="button" @click="walkInTotal=null; walkInReason=''; fillCash()">{{ __('settings.walk_in_total_reset') }}</button>
                    </section>
                    <div class="pos-grand-total"><b>{{ __('pharmacy_ui.pos_total') }}</b><strong x-text="'AFN '+money(grandTotal)"></strong></div>
                </section>

                <section class="pos-right-card pos-payment-summary">
                    <div><h2>{{ __('pharmacy_ui.pos_payment') }}</h2><p>{{ __('pharmacy_ui.pos_payment_help') }}</p><span class="pos-remaining" x-text="@js(__('pharmacy_ui.pos_remaining'))+' AFN '+money(grandTotal)"></span> <small>F4 / Ctrl + Enter</small></div>
                    <button type="button" @click="openPayment()" :disabled="busy || !cart.length || hasShortage">{{ __('pharmacy_ui.pos_pay') }} →</button>
                </section>

                <section class="pos-right-card pos-notes">
                    <h2>{{ __('pharmacy_ui.pos_sale_notes') }}</h2>
                    <textarea x-model="saleNotes" maxlength="1000" rows="2" aria-label="{{ __('pharmacy_ui.pos_sale_notes') }}"></textarea>
                </section>

                <button type="button" class="pos-pay-primary" @click="openPayment()" :disabled="busy || !cart.length || hasShortage"><span>{{ __('pharmacy_ui.pos_pay') }}</span><span><small>F4</small> <strong x-text="'AFN '+money(grandTotal)"></strong></span></button>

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
        browseEnabled: @js($showAvailableMedicines), page: 1, hasMore: false, searchSequence: 0,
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
        busy: false, searching: false, error: '', checkoutKey: null,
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
        openPayment(){ if(this.busy || !this.cart.length || this.hasShortage)return; this.error=''; this.prescriptionReviewed=false; this.paymentOpen=true; },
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
        clearCart(){ this.walkInTotal=null; this.walkInReason=''; ++this.searchSequence; this.searching=false; this.page=1; this.hasMore=false; this.cart=[]; this.results=[]; this.warnings=[]; this.query=''; this.prescriptionReference=''; this.prescriberName=''; this.prescriptionDate=''; this.prescriptionReviewed=false; this.payments=[{method:'cash',amount:0,reference:''}]; this.error=''; this.checkoutKey=null; this.paymentOpen=false; this.saleNotes=''; if(this.browseEnabled)this.search(false) },
        async search(autoAdd=true,page=1){
            const sequence=++this.searchSequence, term=this.query.trim(), location=this.location;
            this.error='';
            if((!term&&!this.browseEnabled)||!location){this.searching=false;this.results=[];this.warnings=[];return}
            const url=@js(route('pharmacy.pos.search'))+'?'+new URLSearchParams({q:term,location,page});
            this.searching=true;this.warnings=[];
            try{
                const response=await fetch(url,{headers:{Accept:'application/json'}});
                const data=await response.json();
                if(sequence!==this.searchSequence||this.query.trim()!==term||this.location!==location)return;
                if(!response.ok){this.error=data.message||this.i18n.search_failed;return}
                this.results=data.data||[];this.warnings=data.warnings||[];this.page=page;this.hasMore=!!data.has_more;
                if(autoAdd&&term&&this.results.length===1&&(this.results[0].barcode===term||this.results[0].code===term))this.add(this.results[0]);
                else if(term&&!this.results.length&&!this.warnings.length)this.error=this.i18n.no_match;
            }catch(e){if(sequence===this.searchSequence)this.error=this.i18n.search_failed}
            finally{if(sequence===this.searchSequence)this.searching=false}
        },
        add(item){ const existing=this.cart.find(v=>v.id===item.id); if(existing)existing.quantity=Number(existing.quantity)+1; else this.cart.push({...item,quantity:1,unit_price:Number(item.price||0),override_price:false,discount_amount:0}); this.query=''; this.results=[]; this.warnings=[]; ++this.searchSequence; this.searching=false; this.page=1; this.hasMore=false; if(this.browseEnabled)this.search(false); this.fillCash(); this.$nextTick(()=>this.$refs.search?.focus()) },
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
            if (!this.checkoutKey) this.checkoutKey=crypto.randomUUID();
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
                const r=await fetch(@js(route('pharmacy.pos.store')),{method:'POST',headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':@js(csrf_token())},body:JSON.stringify(payload)});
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
