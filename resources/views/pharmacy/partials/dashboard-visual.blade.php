@php
    $dashboardUser = auth()->user();
    $dashboardSubscription = $layoutSubscription ?? $tenant->subscription()->first();
    $dashboardCounts = $alerts['counts'];
    $lowStockRows = collect($alerts['low_stock'] ?? [])->take(4);
    $expiringRows = collect($alerts['near_expiry'] ?? [])->take(4);
    $licenseEnd = $dashboardSubscription?->status?->value === 'trial'
        ? $dashboardSubscription?->trial_ends_at : $dashboardSubscription?->ends_at;
    $licenseDays = $licenseEnd ? max(0, (int) now()->diffInDays($licenseEnd, false)) : null;
    $licenseState = $dashboardSubscription?->status?->value ?? 'not configured';
    $canSell = $dashboardUser->hasPermission('pos.sell');
    $canBuy = $dashboardUser->hasPermission('purchases.manage');
    $canClose = $dashboardUser->hasPermission('daily_closing.perform');
    $canReport = $dashboardUser->hasPermission('reports.view');
    $referenceMode = $referenceMode ?? false;
    $licenseStart = $licenseState === 'trial' ? $dashboardSubscription?->trial_started_at : $dashboardSubscription?->starts_at;
    $licenseDuration = $licenseStart && $licenseEnd ? max(1, (float) $licenseStart->diffInDays($licenseEnd)) : 365;
    $licenseProgress = $licenseEnd ? min(100, max(0, (($licenseDuration - (float) $licenseDays) / $licenseDuration) * 100)) : 0;
    $selectedChart = $chartSeries[$selectedPeriod] ?? [];
    $chartPointList = static function (array $rows, string $key): string {
        $values = array_map(fn ($row) => (float) $row[$key], $rows);
        $maximum = max(1, ...$values);
        $points = [];
        foreach ($values as $index => $value) {
            $points[] = number_format(($index / max(1, count($values) - 1)) * 1000, 2, '.', '').','.number_format(137 - $value / $maximum * 111, 2, '.', '');
        }

        return implode(' ', $points);
    };
@endphp
@if($referenceMode)
<script>
function phxDashboard(series) {
    return {
        period: @js($selectedPeriod ?? 'today'), series,
        lastRefresh: Date.now(),
        init() {
            this.visibilityHandler = () => {
                if (!document.hidden && Date.now() - this.lastRefresh > 20000) window.location.reload();
            };
            this.focusHandler = () => {
                if (Date.now() - this.lastRefresh > 20000) window.location.reload();
            };
            this.broadcast = typeof BroadcastChannel !== 'undefined'
                ? new BroadcastChannel('darmaltoon-pharmacy-updates') : null;
            if (this.broadcast) this.broadcast.onmessage = event => {
                if (event.data?.type === 'sale.completed' || event.data?.type === 'sync.completed') {
                    if (!document.hidden) window.location.reload();
                    else this.lastRefresh = 0;
                }
            };
            document.addEventListener('visibilitychange', this.visibilityHandler);
            window.addEventListener('focus', this.focusHandler);
            // Poll only while the dashboard is visible; no repeated heavy API calls.
            this.refreshInterval = setInterval(() => {
                if (!document.hidden && Date.now() - this.lastRefresh > 60000) window.location.reload();
            }, 60000);
            this.keyHandler = (event) => {
                if (event.ctrlKey || event.altKey || event.metaKey || ['INPUT', 'TEXTAREA', 'SELECT'].includes(document.activeElement?.tagName)) return;
                const selector = {F2:'.phx-action-blue', F3:'.phx-action-green', F4:'.phx-action-orange'}[event.key];
                const action = selector ? this.$el.querySelector(selector) : null;
                if (action) { event.preventDefault(); window.location.assign(action.href); }
            };
            window.addEventListener('keydown', this.keyHandler);
        },
        destroy() {
            window.removeEventListener('keydown', this.keyHandler);
            document.removeEventListener('visibilitychange', this.visibilityHandler);
            window.removeEventListener('focus', this.focusHandler);
            clearInterval(this.refreshInterval);
            this.broadcast?.close();
        },
        chart() { return this.series[this.period] || []; },
        sales() { return this.chart().reduce((n, p) => n + Number(p.sales || 0), 0); },
        invoices() { return this.chart().reduce((n, p) => n + Number(p.invoices || 0), 0); },
        average() { return this.invoices() ? this.sales() / this.invoices() : 0; },
        money(n) { return 'AFN ' + Number(n || 0).toLocaleString('en-US', {minimumFractionDigits:2, maximumFractionDigits:2}); },
        chartPoints() {
            const values = this.chart().map(p => Number(p.sales || 0));
            if (!values.length) return '';
            const max = Math.max(1, ...values);
            return values.map((value, index) => ((index / Math.max(1, values.length - 1)) * 1000).toFixed(2) + ',' + (137 - value / max * 111).toFixed(2)).join(' ');
        },
        chartPointsInvoices() {
            const values = this.chart().map(p => Number(p.invoices || 0));
            if (!values.length) return '';
            const max = Math.max(1, ...values);
            return values.map((value, index) => ((index / Math.max(1, values.length - 1)) * 1000).toFixed(2) + ',' + (137 - value / max * 111).toFixed(2)).join(' ');
        }
    };
}
</script>
@endif
<div class="phx-dashboard" @if($referenceMode) data-dashboard-version="screenshot-20261023-v2" x-data="phxDashboard(@js($chartSeries))" @else data-dashboard-version="restored-production-design" @endif>
    <header class="phx-heading">
        <h1>{{ __('pharmacy.nav.dashboard') }}</h1>
        <p>{{ __('pharmacy_dashboard.welcome') }} {{ $dashboardUser->name }} <span class="phx-heading-separator">|</span> {{ \Carbon\CarbonImmutable::parse($businessDate)->format('Y-m-d') }}</p>
    </header>
    <section class="phx-kpis" aria-label="{{ __('pharmacy_dashboard.pharmacy_overview') }}">
        <article class="phx-kpi phx-green">
            <span class="phx-kpi-art" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 21V13H8V21M10 21V8H14V21M16 21V4H20V21M3 21H21"/></svg></span>
            <div class="phx-kpi-copy"><span>{{ __('pharmacy_dashboard.sales_today') }}</span><strong>AFN {{ number_format($todaySales, 2) }}</strong><small>{{ number_format($todayTransactions) }} {{ __('pharmacy_dashboard.invoices') }}</small></div>
        </article>
        <article class="phx-kpi phx-blue">
            <span class="phx-kpi-art" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M3 4H5L7.2 15H18.5L21 7H6M8 20A1 1 0 1 0 10 20A1 1 0 1 0 8 20M17 20A1 1 0 1 0 19 20A1 1 0 1 0 17 20"/></svg></span>
            <div class="phx-kpi-copy"><span>{{ __('pharmacy_dashboard.purchases_today') }}</span><strong>AFN {{ number_format($todayPurchaseValue, 2) }}</strong><small>{{ number_format($purchaseOrdersToday) }} {{ __('pharmacy_dashboard.purchases_count') }}</small></div>
        </article>
        <article class="phx-kpi phx-amber">
            <span class="phx-kpi-art" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 7L12 3L20 7L12 11Z M4 7V17L12 21V11M20 7V17L12 21"/></svg></span>
            <div class="phx-kpi-copy"><span>{{ __('pharmacy_dashboard.low_stock_items') }}</span><strong>{{ number_format($dashboardCounts['low_stock']) }}</strong><small>{{ __('pharmacy_dashboard.below_threshold') }}</small></div>
        </article>
        <article class="phx-kpi phx-pink">
            <span class="phx-kpi-art" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 5H20V21H4Z M4 9H20M8 2V7M16 2V7"/></svg></span>
            <div class="phx-kpi-copy"><span>{{ __('pharmacy_dashboard.expiring_soon') }}</span><strong>{{ number_format($dashboardCounts['near_expiry']) }}</strong><small>{{ __('pharmacy_dashboard.within') }} {{ $alerts['policy']['near_expiry_days'] ?? 90 }} {{ __('pharmacy_dashboard.days') }}</small></div>
        </article>
        <article class="phx-kpi phx-violet">
            <span class="phx-kpi-art" aria-hidden="true"><svg viewBox="0 0 24 24"><path d="M4 5H19V8M4 5V20H21V8H4Z M15 12H21V17H15Z"/></svg></span>
            <div class="phx-kpi-copy"><span>{{ __('pharmacy_dashboard.cash_in_safe') }}</span><strong>@if($dashboardUser->hasPermission('safe.view'))AFN {{ number_format($cashSafeBalance, 2) }}@else — @endif</strong><small>@if($dashboardUser->hasPermission('safe.view')){{ __('pharmacy_dashboard.recorded_balance') }}@endif</small></div>
        </article>
    </section>
    <div class="phx-columns">
        <div class="phx-center">
            <section class="phx-panel phx-sales-panel" aria-label="Sales overview">
                <div class="phx-panel-heading">
                    <h2><span class="phx-heading-icon phx-ink-blue">▥</span> {{ __('pharmacy_dashboard.sales_overview') }}</h2>
                    @if($referenceMode)
                    <div class="phx-chart-tabs" role="tablist" aria-label="{{ __('pharmacy_dashboard.sales_overview') }}">
                        @foreach(['today'=>__('pharmacy_dashboard.today'),'week'=>__('pharmacy_dashboard.week'),'month'=>__('pharmacy_dashboard.month'),'year'=>__('pharmacy_dashboard.year')] as $range=>$label)
                            <button type="button" role="tab" @click="period='{{ $range }}'" :aria-selected="(period==='{{ $range }}').toString()" :class="{ 'selected': period==='{{ $range }}' }">{{ $label }}</button>
                        @endforeach
                    </div>
                </div>
                <div class="phx-sales-content">
                    <div class="phx-chart-area">
                        <div class="phx-chart-plot">
                            <div class="phx-chart-grid" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
                            <svg class="phx-chart-svg" viewBox="0 0 1000 150" preserveAspectRatio="none" role="img" aria-label="Sales and invoice trends">
                                <polyline :points="chartPoints()" fill="none" stroke="#316bff" stroke-width="2.5" vector-effect="non-scaling-stroke" stroke-linecap="round" stroke-linejoin="round"></polyline>
                                <polyline :points="chartPointsInvoices()" fill="none" stroke="#9ab0c9" stroke-width="1.1" stroke-dasharray="4 4" vector-effect="non-scaling-stroke"></polyline>
                            </svg>
                        </div>
                        <div class="phx-chart-labels" :style="'grid-template-columns:repeat('+chart().length+',minmax(0,1fr))'">
                            <template x-for="(point, index) in chart()" :key="period+'-'+index"><span x-text="point.label" :class="{'phx-label-hidden':chart().length>12 && index%2!==0}"></span></template>
                        </div>
                        <div class="phx-chart-legend"><span><i class="phx-dot-blue"></i> {{ __('pharmacy_dashboard.sales_afn') }}</span><span><i class="phx-dot-gray"></i> {{ __('pharmacy_dashboard.invoices') }}</span></div>
                    </div>
                    <div class="phx-sales-summary">
                        <strong x-text="money(sales())"></strong><small>{{ __('pharmacy_dashboard.total_sales') }}</small>
                        <strong x-text="invoices().toLocaleString('en-US')"></strong><small>{{ __('pharmacy_dashboard.total_invoices') }}</small>
                        <strong x-text="money(average())"></strong><small>{{ __('pharmacy_dashboard.average_invoice') }}</small>
                    </div>
                </div>
                    @else
                    <div class="phx-chart-tabs" aria-label="{{ __('pharmacy_dashboard.sales_overview') }}">
                        @foreach(['today'=>__('pharmacy_dashboard.today'),'week'=>__('pharmacy_dashboard.week'),'month'=>__('pharmacy_dashboard.month'),'year'=>__('pharmacy_dashboard.year')] as $range=>$label)
                            <a href="{{ request()->fullUrlWithQuery(['period' => $range]) }}" @if($selectedPeriod === $range) class="selected" aria-current="true" @endif>{{ $label }}</a>
                        @endforeach
                    </div>
                </div>
                <div class="phx-sales-content">
                    <div class="phx-chart-area">
                        <div class="phx-chart-plot">
                            <div class="phx-chart-grid" aria-hidden="true"><span></span><span></span><span></span><span></span><span></span></div>
                            <svg class="phx-chart-svg" viewBox="0 0 1000 150" preserveAspectRatio="none" role="img" aria-label="{{ __('pharmacy_dashboard.sales_overview') }}">
                                <polyline points="{{ $chartPointList($selectedChart, 'sales') }}" fill="none" stroke="#316bff" stroke-width="2.5" vector-effect="non-scaling-stroke" stroke-linecap="round" stroke-linejoin="round"></polyline>
                                <polyline points="{{ $chartPointList($selectedChart, 'invoices') }}" fill="none" stroke="#9ab0c9" stroke-width="1.1" stroke-dasharray="4 4" vector-effect="non-scaling-stroke"></polyline>
                            </svg>
                        </div>
                        <div class="phx-chart-labels" style="grid-template-columns:repeat({{ max(1, count($selectedChart)) }},minmax(0,1fr))">
                            @foreach($selectedChart as $point)<span @class(['phx-label-hidden' => count($selectedChart) > 12 && $loop->index % 2 !== 0])>{{ $point['label'] }}</span>@endforeach
                        </div>
                        <div class="phx-chart-legend"><span><i class="phx-dot-blue"></i> {{ __('pharmacy_dashboard.sales_afn') }}</span><span><i class="phx-dot-gray"></i> {{ __('pharmacy_dashboard.invoices') }}</span></div>
                    </div>
                    <div class="phx-sales-summary">
                        <strong>AFN {{ number_format($periodSales, 2) }}</strong><small>{{ __('pharmacy_dashboard.total_sales') }}</small>
                        <strong>{{ number_format($periodInvoiceCount) }}</strong><small>{{ __('pharmacy_dashboard.total_invoices') }}</small>
                        <strong>AFN {{ number_format($periodInvoiceCount > 0 ? $periodSales / $periodInvoiceCount : 0, 2) }}</strong><small>{{ __('pharmacy_dashboard.average_invoice') }}</small>
                    </div>
                </div>
                    @endif
            </section>
            <div class="phx-tables">
                <section class="phx-panel phx-table-panel">
                    <div class="phx-panel-heading"><h2><span class="phx-heading-icon phx-ink-orange">⬡</span> {{ __('pharmacy_dashboard.low_stock_items') }}</h2><a href="{{ route('pharmacy.alerts.index') }}" aria-label="{{ __('pharmacy_dashboard.view_alerts') }}">{{ __('pharmacy_dashboard.view_all') }}</a></div>
                    <div class="phx-table-scroll"><table class="phx-table">
                        <thead><tr><th>#</th><th>{{ __('pharmacy_dashboard.medicine') }}</th><th>{{ __('pharmacy_dashboard.current_stock') }}</th><th>{{ __('pharmacy_dashboard.min_stock') }}</th><th>{{ __('pharmacy_dashboard.status') }}</th></tr></thead>
                        <tbody>
                        @forelse($lowStockRows as $item)
                            <tr><td>{{ $loop->iteration }}</td><td>{{ $item['name'] }}</td><td class="phx-number">{{ number_format((float)$item['available_quantity'], 0) }}</td><td>{{ number_format((float)$item['threshold'], 0) }}</td><td><span class="phx-pill phx-pill-red">{{ __('pharmacy_dashboard.low_stock') }}</span></td></tr>
                        @empty
                            <tr><td colspan="5" class="phx-empty">{{ __('pharmacy_dashboard.no_low_stock') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table></div>
                </section>
                <section class="phx-panel phx-table-panel">
                    <div class="phx-panel-heading"><h2><span class="phx-heading-icon phx-ink-pink">▣</span> {{ __('pharmacy_dashboard.expiring_soon') }}</h2><a href="{{ route('pharmacy.alerts.index') }}">{{ __('pharmacy_dashboard.view_all') }}</a></div>
                    <div class="phx-table-scroll"><table class="phx-table">
                        <thead><tr><th>#</th><th>{{ __('pharmacy_dashboard.medicine') }}</th><th>{{ __('pharmacy_dashboard.batch_no') }}</th><th>{{ __('pharmacy_dashboard.expiry_date') }}</th><th>{{ __('pharmacy_dashboard.days_left') }}</th></tr></thead>
                        <tbody>
                        @forelse($expiringRows as $item)
                            @php $daysRemaining = (int) \Carbon\CarbonImmutable::parse($businessDate)->diffInDays(\Carbon\CarbonImmutable::parse($item['expires_at']), false); @endphp
                            <tr><td>{{ $loop->iteration }}</td><td>{{ $item['name'] }}</td><td>{{ $item['batch_number'] }}</td><td>{{ $item['expires_at'] }}</td><td><span class="phx-pill {{ $daysRemaining <= 30 ? 'phx-pill-amber' : 'phx-pill-blue' }}">{{ $daysRemaining }} {{ __('pharmacy_dashboard.days') }}</span></td></tr>
                        @empty
                            <tr><td colspan="5" class="phx-empty">{{ __('pharmacy_dashboard.no_expiries') }}</td></tr>
                        @endforelse
                        </tbody>
                    </table></div>
                </section>
            </div>
            @if($canSell)
            <section class="phx-panel phx-recent">
                <div class="phx-panel-heading"><h2><span class="phx-heading-icon phx-ink-blue">▤</span> {{ __('pharmacy_dashboard.recent_transactions') }}</h2>@if($canSell)<a href="{{ route('pharmacy.pos.invoices') }}">{{ __('pharmacy_dashboard.view_all') }}</a>@endif</div>
                <div class="phx-table-scroll"><table class="phx-table">
                    <thead><tr><th>#</th><th>{{ __('pharmacy_dashboard.date_time') }}</th><th>{{ __('pharmacy_dashboard.type') }}</th><th>{{ __('pharmacy_dashboard.invoice_purchase') }}</th><th>{{ __('pharmacy_dashboard.customer_supplier') }}</th><th>{{ __('pharmacy_dashboard.items') }}</th><th>{{ __('pharmacy_dashboard.total_afn') }}</th><th>{{ __('pharmacy_dashboard.payment_method') }}</th><th>{{ __('pharmacy_dashboard.status') }}</th></tr></thead>
                    <tbody>
                    @forelse($recentSales->take(5) as $sale)
                        <tr>
                            <td>{{ $loop->iteration }}</td>
                            <td>{{ $sale->completed_at?->format('d M Y H:i') ?? '—' }}</td>
                            <td><span class="phx-pill phx-pill-blue">{{ __('pharmacy_dashboard.sale') }}</span></td>
                            <td class="phx-transaction-code">{{ $sale->sale_number }}</td>
                            <td>{{ $sale->customer?->name ?? __('pharmacy_dashboard.walk_in') }}</td>
                            <td>{{ $sale->lines_count }}</td>
                            <td>{{ number_format((float)$sale->grand_total, 2) }}</td>
                            <td>{{ ucfirst(str_replace('_', ' ', (string)($sale->payments->first()?->method ?? '—'))) }}</td>
                            <td><span class="phx-pill {{ $sale->payment_status === 'paid' ? 'phx-pill-green' : 'phx-pill-amber' }}">{{ ucfirst(str_replace('_', ' ', (string)$sale->payment_status)) }}</span></td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="phx-empty">{{ __('pharmacy_dashboard.no_transactions') }}</td></tr>
                    @endforelse
                    </tbody>
                </table></div>
            </section>
            @endif
        </div>
        <aside class="phx-rail">
            <section class="phx-panel phx-license">
                <div class="phx-panel-heading"><h2><span class="phx-heading-icon phx-ink-green">⬡</span> {{ __('pharmacy_dashboard.license') }}</h2><span class="phx-license-tag">{{ ucfirst($licenseState) }}</span></div>
                @if($licenseEnd)
                    <p>{{ __('pharmacy_dashboard.valid_until') }} {{ $licenseEnd->format('d F Y') }}</p>
                    <div class="phx-progress"><span style="width:{{ number_format($licenseProgress, 2, ".", "") }}%"></span></div>
                    <div class="phx-license-detail"><span>{{ number_format($licenseDays) }} {{ __('pharmacy_dashboard.days_remaining') }}</span><span>{{ $licenseDays > 0 ? __('pharmacy_review.active') : __('pharmacy_review.expired') }}</span></div>
                @else
                    <p>{{ $dashboardSubscription ? __('pharmacy_dashboard.no_expiry') : __('pharmacy_dashboard.no_subscription') }}</p>
                    <div class="phx-progress"><span style="width:{{ $dashboardSubscription ? 100 : 0 }}%"></span></div>
                @endif
                <div class="phx-license-perks">
                    @if($canReport)<span>✓ Reports</span>@endif
                    @if($canBuy)<span>✓ Purchases</span>@endif
                    @if($canSell)<span>✓ POS Access</span>@endif
                    @if($dashboardUser->hasPermission('inventory.manage'))<span>✓ Inventory</span>@endif
                </div>
            </section>
            <section class="phx-panel phx-quick">
                <div class="phx-panel-heading"><h2><span class="phx-heading-icon phx-ink-orange">ϟ</span> {{ __('pharmacy_dashboard.quick_actions') }}</h2></div>
                <div class="phx-action-stack">
                    @if($canSell)<a class="phx-action phx-action-blue" href="{{ route('pharmacy.pos.index') }}"><span>＋</span> {{ __('pharmacy_dashboard.new_sale') }} <kbd>F2</kbd></a>@endif
                    @if($canBuy)<a class="phx-action phx-action-green" href="{{ route('pharmacy.purchase-orders.create') }}"><span>🛒</span> {{ __('pharmacy_dashboard.new_purchase') }} <kbd>F3</kbd></a>@endif
                    @if($canClose)<a class="phx-action phx-action-orange" href="{{ route('pharmacy.daily-closing.index') }}"><span>▣</span> {{ __('pharmacy_dashboard.daily_closing') }} <kbd>F4</kbd></a>@endif
                    @if($canReport)<a class="phx-action phx-action-purple" href="{{ route('pharmacy.reports.index') }}"><span>▥</span> {{ __('pharmacy_dashboard.view_reports') }}</a>@endif
                    <a class="phx-action phx-action-light" href="{{ route('pharmacy.alerts.index') }}"><span>↻</span> {{ __('pharmacy_dashboard.stock_alerts') }}</a>
                    @if(!$referenceMode)
                        @if($dashboardUser->hasPermission('medicines.manage'))<a class="phx-action phx-action-light" href="{{ route('pharmacy.medicines.create') }}">{{ __('pharmacy.nav.medicines') }} ＋</a>@endif
                        @if($dashboardUser->hasPermission('inventory.manage'))<a class="phx-action phx-action-light" href="{{ route('pharmacy.inventory.index') }}">{{ __('pharmacy.nav.inventory') }}</a>@endif
                        @if($dashboardUser->hasPermission('customers.manage'))<a class="phx-action phx-action-light" href="{{ route('pharmacy.customers.index') }}">{{ __('pharmacy.nav.customers') }}</a>@endif
                        @if($dashboardUser->hasPermission('safe.view'))<a class="phx-action phx-action-light" href="{{ route('pharmacy.safe.index') }}">{{ __('safe.nav') }}</a>@endif
                    @endif
                </div>
            </section>
            <section class="phx-panel phx-overview">
                <div class="phx-panel-heading"><h2><span class="phx-heading-icon phx-ink-blue">⌂</span> {{ __('pharmacy_dashboard.pharmacy_overview') }}</h2>@if($canReport)<a href="{{ route('pharmacy.reports.index') }}">{{ __('pharmacy_dashboard.view_reports') }}</a>@endif</div>
                <div class="phx-overview-row"><span>{{ __('pharmacy_dashboard.total_medicines') }}</span><strong>{{ number_format($overviewMedicines) }}</strong></div>
                <div class="phx-overview-row"><span>{{ __('pharmacy_dashboard.total_batches') }}</span><strong>{{ number_format($overviewBatches) }}</strong></div>
                <div class="phx-overview-row"><span>{{ __('pharmacy_dashboard.total_suppliers') }}</span><strong>{{ number_format($overviewSuppliers) }}</strong></div>
                <div class="phx-overview-row"><span>{{ __('pharmacy_dashboard.total_customers') }}</span><strong>{{ number_format($activeCustomers) }}</strong></div>
                <div class="phx-overview-row phx-overview-total"><span>{{ __('pharmacy_dashboard.sales_month') }}</span><strong>AFN {{ number_format($monthSalesValue, 2) }}</strong></div>
                <div class="phx-overview-row"><span>{{ __('pharmacy_dashboard.purchases_month') }}</span><strong>AFN {{ number_format($monthPurchaseValue, 2) }}</strong></div>
            </section>
        </aside>
    </div>
</div>
