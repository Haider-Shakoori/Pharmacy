@extends('layouts.platform')

@section('title', 'Pharmacies — Platform Admin')

@section('content')
<div class="mx-auto max-w-7xl space-y-5">
    <div class="flex flex-col justify-between gap-3 sm:flex-row sm:items-end">
        <div>
            <p class="text-sm font-semibold text-teal-700">Tenant management</p>
            <h2 class="mt-1 text-3xl font-bold tracking-tight">Pharmacies</h2>
        </div>
        <a href="{{ route('platform.tenants.create') }}" class="rounded-xl bg-teal-700 px-4 py-2.5 text-sm font-bold text-white">Add pharmacy</a>
    </div>

    <form method="GET" class="grid gap-3 rounded-2xl border border-slate-200 bg-white p-4 sm:grid-cols-[1fr_180px_auto]">
        <input name="search" value="{{ $search }}" placeholder="Search name or slug"
               class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
        <select name="status" class="rounded-xl border border-slate-300 px-3 py-2.5 text-sm">
            <option value="">All statuses</option>
            @foreach (['active', 'suspended', 'archived'] as $option)
                <option value="{{ $option }}" @selected($status === $option)>{{ ucfirst($option) }}</option>
            @endforeach
        </select>
        <button class="rounded-xl bg-slate-900 px-4 py-2.5 text-sm font-bold text-white">Filter</button>
    </form>

    <div class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div class="overflow-x-auto">
            <table class="min-w-full text-start text-sm">
                <thead class="bg-slate-50 text-xs uppercase tracking-wide text-slate-500">
                    <tr>
                        <th class="px-4 py-3 text-start">Pharmacy</th>
                        <th class="px-4 py-3 text-start">Status</th>
                        <th class="px-4 py-3 text-start">Provisioning</th>
                        <th class="px-4 py-3 text-start">Domain</th>
                        <th class="px-4 py-3 text-start">Locale</th>
                        <th class="px-4 py-3 text-start">Last login</th>
                        <th class="px-4 py-3 text-start">Access email</th>
                        <th class="px-4 py-3 text-start">WhatsApp</th>
                        <th class="px-4 py-3 text-end">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @forelse ($tenants as $tenant)
                        <tr>
                            <td class="px-4 py-3">
                                <p class="font-semibold">{{ $tenant->name }}</p>
                                <p class="text-xs text-slate-500">{{ $tenant->slug }}</p>
                            </td>
                            <td class="px-4 py-3"><span class="rounded-full bg-slate-100 px-2.5 py-1 text-xs font-semibold">{{ $tenant->status->value }}</span></td>
                            <td class="px-4 py-3">{{ str_replace('_', ' ', $tenant->provisioning_status) }}</td>
                            <td class="px-4 py-3 text-xs">{{ $tenant->domains->first()?->domain ?? '—' }}</td>
                            <td class="px-4 py-3">{{ strtoupper($tenant->locale) }}</td>
                            <td class="px-4 py-3 text-xs">
                                @php($login = $lastLogins[$tenant->id] ?? null)
                                @if (is_array($login) && isset($login['at']))
                                    <p class="font-semibold text-slate-800">{{ \Carbon\CarbonImmutable::parse($login['at'])->timezone($tenant->timezone)->format('d M Y, h:i A') }}</p>
                                    <p class="text-slate-500">{{ $login['name'] }} ({{ $login['email'] }})</p>
                                    <p class="text-slate-400">{{ $tenant->timezone }}</p>
                                @elseif (is_array($login) && !empty($login['unavailable']))
                                    <span class="text-amber-700">Unavailable</span>
                                @else
                                    <span class="text-slate-500">Never logged in</span>
                                @endif
                            </td>
                            <td class="px-4 py-3 text-xs">
                                @php($attempts = $emailAttempts[$tenant->id] ?? collect())
                                @if ($attempts->isEmpty())
                                    <span class="text-slate-500">No recorded attempt</span>
                                @else
                                    @php($latest = $attempts->first())
                                    <p class="font-semibold">{{ ucfirst($latest->status) }}</p>
                                    <p class="text-slate-500">{{ $latest->created_at }}</p>
                                    <details><summary class="cursor-pointer">History ({{ $attempts->count() }})</summary>
                                        @foreach ($attempts as $attempt)
                                            <p>{{ $attempt->created_at }} — {{ $attempt->status }}</p>
                                        @endforeach
                                    </details>
                                @endif
                                <a href="https://cpanel.darmaltoon.com/" target="_blank" rel="noopener noreferrer" class="mt-1 inline-block text-teal-700 underline">Check delivery in cPanel</a>
                                <p class="text-slate-500">Email → Track Delivery. SMTP submission is not delivery confirmation.</p>
                            </td>
                            <td class="px-4 py-3 text-xs">
                                @php($waAttempts = $whatsappAttempts[$tenant->id] ?? collect())
                                @if ($waAttempts->isEmpty())
                                    <span class="text-slate-500">No attempt</span>
                                @else
                                    <p class="font-semibold">{{ ucfirst($waAttempts->first()->status) }}</p>
                                    <p class="text-slate-500">{{ $waAttempts->first()->created_at }}</p>
                                    <details><summary>History ({{ $waAttempts->count() }})</summary>
                                        @foreach ($waAttempts as $attempt)
                                            <p>{{ $attempt->created_at }} — {{ $attempt->status }}</p>
                                        @endforeach
                                    </details>
                                @endif
                            </td>
                            <td class="px-4 py-3">
                                <div class="flex flex-wrap justify-end gap-2">
                                    @if ($tenant->provisioning_status === 'application_ready')
                                        <form method="POST" action="{{ route('platform.tenants.send-access-email', $tenant) }}" onsubmit="return confirm('Send secure password setup link to the registered owner?');">
                                            @csrf
                                            <button type="submit" class="rounded-lg bg-teal-700 px-2.5 py-1.5 text-xs font-semibold text-white">Send login email</button>
                                        </form>
                                    @endif
                                    @if ($tenant->provisioning_status === 'application_ready' && config('relaywa-integration.invitation_enabled', false))
                                        <form method="POST" action="{{ route('platform.tenants.send-access-whatsapp', $tenant) }}" onsubmit="return confirm('Send WhatsApp invitation to the registered owner?');">
                                            @csrf
                                            <button type="submit" class="rounded-lg bg-emerald-700 px-2.5 py-1.5 text-xs font-semibold text-white">Send WhatsApp</button>
                                        </form>
                                    @endif
                                    <a href="{{ route('platform.tenants.logins', $tenant) }}" class="rounded-lg border border-teal-300 px-2.5 py-1.5 text-xs font-semibold text-teal-800">User logins</a>
                                    <a href="{{ route('platform.tenants.edit', $tenant) }}" class="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-semibold">Edit</a>
                                    @foreach (['active', 'suspended', 'archived'] as $nextStatus)
                                        @if ($tenant->status->value !== $nextStatus)
                                            <form method="POST" action="{{ route('platform.tenants.status', [$tenant, $nextStatus]) }}">
                                                @csrf
                                                @method('PUT')
                                                <button class="rounded-lg border border-slate-300 px-2.5 py-1.5 text-xs font-semibold">{{ ucfirst($nextStatus) }}</button>
                                            </form>
                                        @endif
                                    @endforeach
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="9" class="px-4 py-10 text-center text-slate-500">No pharmacies match this filter.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($tenants->hasPages())
            <div class="border-t border-slate-100 px-4 py-3">{{ $tenants->links() }}</div>
        @endif
    </div>
</div>
@endsection
