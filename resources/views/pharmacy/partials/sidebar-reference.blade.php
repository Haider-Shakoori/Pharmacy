@php
$refLinks = [
 ['dashboard.view','pharmacy.dashboard','dashboard',__('pharmacy.nav.dashboard')],
 ['pos.sell','pharmacy.pos.index','pos','Point of Sale'],
 ['pos.sell','pharmacy.pos.invoices','invoice','Sales'],
 ['medicines.manage','pharmacy.medicines.index','medicine',__('pharmacy.nav.medicines')],
 ['inventory.manage','pharmacy.inventory.index','inventory',__('pharmacy.nav.inventory')],
 ['purchases.manage','pharmacy.purchase-orders.index','purchase',__('pharmacy.nav.purchasing')],
 ['purchases.manage','pharmacy.suppliers.index','supplier',__('pharmacy.nav.supplier_list')],
 ['customers.manage','pharmacy.customers.index','customers',__('pharmacy.nav.customers')],
 ['safe.view','pharmacy.safe.index','safe',__('safe.nav')],
 ['accounting.manage','pharmacy.accounting.index','accounting',__('pharmacy.nav.accounting')],
 ['daily_closing.perform','pharmacy.daily-closing.index','closing',__('pharmacy.nav.daily_closing')],
 ['reports.view','pharmacy.reports.index','reports',__('pharmacy.nav.reports')],
 ['dashboard.view','pharmacy.alerts.index','alerts',__('pharmacy.nav.alerts')],
 ['users.manage','pharmacy.users.index','users',__('pharmacy.nav.users')],
 ['roles.manage','pharmacy.roles.index','roles',__('pharmacy.nav.roles_permissions')],
 ['settings.manage','pharmacy.settings.edit','settings',__('pharmacy.nav.settings')],
];
@endphp
<div class="ref-sidebar-inner">
 <div class="ref-brand"><div class="ref-brand-logo" aria-hidden="true"><svg viewBox="0 0 36 36" fill="none"><circle cx="18" cy="18" r="17" fill="#F1FAFF"/><path d="M8 25 17.6 7l10.5 18h-6.2l-4.3-8.2L13.3 25H8Z" fill="#0B3559"/><path d="m18 15 9.3 10h-7.1l-5.5-5.6L18 15Z" fill="#38C6DA"/></svg></div><div class="dt-sidebar-copy"><strong>Darmaltoon</strong><small>Pharmacy Management</small></div></div>
 <nav class="ref-side-links" aria-label="Pharmacy modules">
 @foreach([
  ['Workspace',0,3],
  ['Inventory & supply',3,7],
  ['Finance & reports',7,13],
  ['Administration',13,16],
 ] as [$section,$start,$stop])
 @php
  $visibleLinks=collect(array_slice($refLinks,$start,$stop-$start))->filter(fn($item)=>auth()->user()->hasPermission($item[0]) || ($item[1]==='pharmacy.purchase-orders.index' && auth()->user()->hasAnyPermission(['purchases.approve','purchases.pay'])));
 @endphp
 @if($visibleLinks->isNotEmpty())
 <div class="ref-side-section"><div class="ref-side-heading dt-sidebar-copy">{{ $section }}</div>
 @foreach($visibleLinks as [$permission,$route,$icon,$label])
 {!! $link($route,$label,$icon,request()->routeIs($route) || ($route==='pharmacy.purchase-orders.index' && request()->routeIs('pharmacy.purchase-orders.*')) || ($route==='pharmacy.medicines.index' && request()->routeIs('pharmacy.medicines.*')) || ($route==='pharmacy.inventory.index' && request()->routeIs('pharmacy.inventory.*')) || ($route==='pharmacy.customers.index' && request()->routeIs('pharmacy.customers.*')) || ($route==='pharmacy.users.index' && request()->routeIs('pharmacy.users.*')) || ($route==='pharmacy.suppliers.index' && request()->routeIs('pharmacy.suppliers.*'))) !!}
 @endforeach
 </div>
 @endif
 @endforeach
 </nav>
 <div class="ref-side-footer dt-sidebar-copy"><span class="ref-side-footer-icon" aria-hidden="true"><svg viewBox="0 0 48 48"><rect width="48" height="48" rx="6" fill="#C6E8E3"/><path d="M5 21h38v22H5z" fill="#2A6072"/><path d="M2 20 9 8h30l7 12" fill="#4CBBA5"/><path d="M10 20V9m9 11V9m10 11V9m9 11V9" stroke="#DDF9F3" stroke-width="3"/><rect x="19" y="26" width="11" height="17" fill="#E8F5EF"/><path d="M24.5 29v11M20 34.5h9" stroke="#2E8E7D" stroke-width="2"/></svg></span><div><small class="ref-footer-kicker">Pharmacy</small><strong>{{ $layoutTenant->name }}</strong><small>Pharmacy workspace</small></div><span class="ref-footer-caret">⌄</span></div>
</div>
