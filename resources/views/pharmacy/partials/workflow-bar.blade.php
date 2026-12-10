@php($layoutTenant = $layoutTenant ?? app(\App\Support\Tenancy\TenantContext::class)->tenant())
<div class="phx-workflow-bar">
<nav class="phx-quick-actions" aria-label="Quick actions">
@if(auth()->user()->hasPermission('pos.sell'))<a class="phx-quick-action phx-quick-primary" href="{{ route('pharmacy.pos.index') }}" data-workflow-shortcut="1" title="{{ __('pharmacy_ui.shortcut') }}: Ctrl+Alt+1" >✚ {{ __('pharmacy_ui.quick_new_sale') }} <kbd>Ctrl+Alt+1</kbd></a>@endif
@if(\Illuminate\Support\Facades\Route::has('pharmacy.returns.index') && auth()->user()->hasPermission('returns.manage'))<a class="phx-quick-action" href="{{ route('pharmacy.returns.index') }}" data-workflow-shortcut="2" title="{{ __('pharmacy_ui.shortcut') }}: Ctrl+Alt+2" >↩ {{ __('pharmacy_ui.returns_title') }} <kbd>Ctrl+Alt+2</kbd></a>@endif
@if(auth()->user()->hasPermission('daily_closing.perform'))<a class="phx-quick-action" href="{{ route('pharmacy.daily-closing.index') }}" data-workflow-shortcut="3" title="{{ __('pharmacy_ui.shortcut') }}: Ctrl+Alt+3" >◷ {{ __('pharmacy.nav.daily_closing') }} <kbd>Ctrl+Alt+3</kbd></a>@endif
@if(auth()->user()->hasPermission('safe.view'))<a class="phx-quick-action" href="{{ route('pharmacy.safe.index') }}" data-workflow-shortcut="4" title="{{ __('pharmacy_ui.shortcut') }}: Ctrl+Alt+4" >▣ {{ __('safe.nav') }} <kbd>Ctrl+Alt+4</kbd></a>@endif
</nav>
<div class="phx-web-status" style="display:none" data-web-sale-status
 data-status-url="{{ (auth()->user()->hasPermission('pos.sell') && \Illuminate\Support\Facades\Route::has('pharmacy.pos.web-status')) ? route('pharmacy.pos.web-status') : '' }}"
 data-scope="{{ $layoutTenant->slug }}-{{ auth()->user()->getKey() }}">
 <span class="phx-status-dot" aria-hidden="true"></span>
 <div class="phx-status-copy" role="status" aria-live="polite">
  <strong data-web-status-label>{{ __('pharmacy_ui.status_retrying') }}</strong>
  <small data-web-status-description>{{ __('pharmacy_ui.status_browser_only') }}</small>
 </div>
 @if(auth()->user()->hasPermission('pos.sell'))
  <button type="button" class="phx-status-retry" data-web-status-retry>{{ __('pharmacy_ui.status_retry') }}</button>
  <a class="phx-status-review" data-web-status-review href="{{ route('pharmacy.pos.invoices') }}">{{ __('pharmacy_ui.status_review') }}</a>
 @endif
</div>
</div>
