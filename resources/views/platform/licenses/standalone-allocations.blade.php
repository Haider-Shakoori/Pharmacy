@extends('layouts.platform')
@section('title', 'Offline installation allocations — Darmaltoon')
@section('content')
<div class="mx-auto max-w-6xl space-y-6">
    <div>
        <a href="{{ route('platform.licenses.show', $subscription) }}" class="text-sm font-semibold text-teal-700">Back to license</a>
        <h2 class="mt-2 text-2xl font-bold">Independent offline installations</h2>
        <p class="mt-2 text-sm text-slate-600">Reserved capacity is not pooled across disconnected databases. Existing records remain intact. All new reservations are checked against the fully released policy.</p>
    </div>
    <div class="overflow-x-auto rounded-xl border bg-white p-4">
        <table class="w-full text-sm">
            <thead><tr class="border-b text-start"><th>Installation ID</th><th>Users</th><th>Branches</th><th>LAN</th><th>Status</th></tr></thead>
            <tbody>
            @forelse ($rows as $row)
                <tr class="border-b"><td class="py-3 font-mono">{{ $row->device_id }}</td><td>{{ $row->max_active_users }}</td>
                    <td>{{ $row->max_branches }}</td><td>{{ $row->max_lan_terminals }}</td>
                    <td>@if ($devices->get($row->device_id)?->revoked_at) Revoked — allocation retained
                        @elseif ($devices->has($row->device_id)) Enrolled @else Reserved @endif</td></tr>
            @empty <tr><td colspan="5" class="py-4">No independent installation allocations.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>
    <form method="POST" action="{{ route('platform.license-security.standalone-allocation', $subscription) }}" class="space-y-4 rounded-xl border bg-white p-5">
        @csrf
        <h3 class="text-lg font-bold">Reserve capacity and issue a one-time key</h3>
        <label class="block">Installation ID shown on the Windows activation screen<input class="mt-1 block w-full rounded border p-2" name="device_id" required maxlength="36"></label>
        <div class="grid gap-4 sm:grid-cols-3">
            <label>Active users (owner included)<input class="mt-1 block w-full rounded border p-2" type="number" name="max_active_users" min="1" required></label>
            <label>Branches<input class="mt-1 block w-full rounded border p-2" type="number" name="max_branches" min="0" required></label>
            <label>LAN terminals<input class="mt-1 block w-full rounded border p-2" type="number" name="max_lan_terminals" min="0" required></label>
        </div>
        <label class="block"><input type="checkbox" name="confirm" value="1" required> I confirm the specified installation and capacity.</label>
        <button class="rounded bg-teal-700 px-4 py-2 font-semibold text-white">Issue key</button>
    </form>
    @if ($rows->contains(fn ($row) => $devices->get($row->device_id)?->revoked_at !== null))
    <form method="POST" action="{{ route('platform.license-security.standalone-replace', $subscription) }}" class="space-y-4 rounded-xl border bg-white p-5">
        @csrf
        <h3 class="text-lg font-bold">Replace a revoked installation</h3>
        <p class="text-sm text-slate-600">A replacement is available only after the old device has been revoked for at least seven days. This issues a new installation key; it does not restore, move or reset the old database or administrator credentials.</p>
        <label class="block">Revoked installation<select class="mt-1 block w-full rounded border p-2" name="allocation_id" required>
            @foreach ($rows as $row)
                @if ($devices->get($row->device_id)?->revoked_at)
                    <option value="{{ $row->id }}">{{ $row->device_id }} — revoked {{ $devices->get($row->device_id)->revoked_at->toDateString() }}</option>
                @endif
            @endforeach
        </select></label>
        <label class="block">New installation ID<input class="mt-1 block w-full rounded border p-2" name="device_id" required maxlength="36"></label>
        <label class="block">Reason<select class="mt-1 block w-full rounded border p-2" name="reason" required>
            <option value="hardware_replacement">Hardware replacement</option><option value="device_lost">Lost device</option><option value="security_incident">Security incident</option>
        </select></label>
        <label class="block"><input type="checkbox" name="backup_acknowledged" value="1" required> I understand that database recovery is separate and have reviewed backup availability.</label>
        <label class="block"><input type="checkbox" name="confirm" value="1" required> I authorize this replacement and transfer of reserved capacity.</label>
        <button class="rounded bg-teal-700 px-4 py-2 font-semibold text-white">Transfer and issue replacement key</button>
    </form>
    @endif
</div>
@endsection
