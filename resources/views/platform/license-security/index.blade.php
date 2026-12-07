@extends('layouts.platform')

@section('title', __('license_security.title'))

@section('content')
<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold">{{ __('license_security.title') }}</h1>
        <p class="mt-2 text-slate-700">{{ __('license_security.description') }}</p>
        @if ($canReviewTrials)
            <a class="underline" href="{{ route('platform.license-security.trial-reviews.index') }}">{{ __('license_security.trial_reviews') }}</a>
        @endif
        <form method="GET" action="{{ route('platform.license-security.index') }}" class="mt-4 flex flex-wrap items-end gap-2">
            <label class="block text-sm font-semibold">
                {{ __('license_security.subscription_id') }}
                <input name="subscription_id" value="{{ $subscriptionScope }}" required maxlength="26" autocomplete="off" class="mt-1 block rounded-lg border border-slate-300 p-2">
            </label>
            <button class="rounded-lg bg-slate-800 px-4 py-2 text-white">{{ __('license_security.view_subscription') }}</button>
            @if ($subscriptionScope !== null)
                <a class="rounded-lg border px-4 py-2" href="{{ route('platform.license-security.index') }}">{{ __('license_security.clear_scope') }}</a>
            @endif
        </form>
        @if ($subscriptionScope !== null)
            <p class="mt-2 text-sm font-semibold">{{ __('license_security.scope_note') }}</p>
        @endif
    </header>

    @if ($subscriptionScope !== null)
        @include('platform.entitlements.released-usage')
        @include('platform.license-security.management')
    @endif

    <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">{{ __('license_security.subscriptions') }}</h2>
        <dl class="grid grid-cols-2 gap-3 md:grid-cols-3">
            @foreach ($statuses as $status => $count)
                <div><dt class="text-sm text-slate-700">{{ __('entitlement_admin.status_' . $status) }}</dt><dd class="text-lg font-semibold">{{ $count }}</dd></div>
            @endforeach
        </dl>
    </section>

    <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">{{ __('license_security.device_summary') }}</h2>
        <dl class="grid grid-cols-2 gap-3">
            <div><dt class="text-sm text-slate-700">{{ __('license_security.registrations') }}</dt><dd class="text-lg font-semibold">{{ $registrationCount }}</dd></div>
            <div><dt class="text-sm text-slate-700">{{ __('license_security.stale') }}</dt><dd class="text-lg font-semibold">{{ $staleCount }}</dd></div>
        </dl>
        <div class="overflow-x-auto">
            <table class="w-full table-auto text-start text-sm">
                <caption class="sr-only">{{ __('license_security.device_summary') }}</caption>
                <thead>
                    <tr class="border-b border-slate-200">
                        <th scope="col" class="p-2 text-start">{{ __('license_security.platform') }}</th>
                        <th scope="col" class="p-2 text-start">{{ __('license_security.registrations') }}</th>
                        <th scope="col" class="p-2 text-start">{{ __('license_security.revoked_devices') }}</th>
                        <th scope="col" class="p-2 text-start">{{ __('license_security.enrolled_devices') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($devicePlatforms as $platform => $counts)
                        <tr class="border-b border-slate-100">
                            <th scope="row" class="p-2 text-start">{{ __('license_security.platform_' . $platform) }}</th>
                            <td class="p-2">{{ $counts['active'] }}</td>
                            <td class="p-2">{{ $counts['revoked'] }}</td>
                            <td class="p-2">{{ $counts['enrolled'] ?? __('license_security.unavailable') }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        <p class="text-sm text-slate-700">{{ __('license_security.enrollment_note') }}</p>
        <p class="text-sm text-slate-700">{{ __('license_security.offline_lease_note') }}</p>
    </section>

    <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">{{ __('license_security.allocation_summary') }}</h2>
        @if ($allocationSummary === null)
            <p>{{ __('license_security.unavailable') }}</p>
        @else
            <dl class="grid grid-cols-2 gap-3 md:grid-cols-4">
                @foreach ($allocationSummary as $resource => $total)
                    <div><dt class="text-sm text-slate-700">{{ __('license_security.reserved_' . $resource) }}</dt><dd class="text-lg font-semibold">{{ $total }}</dd></div>
                @endforeach
            </dl>
        @endif
        <p class="text-sm text-slate-700">{{ __('license_security.allocation_note') }}</p>
    </section>

    @if ($subscriptionScope !== null)
        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4" data-lease-observations>
            <h2 class="font-semibold">{{ __('license_security.lease_history') }}</h2>
            <p class="text-sm text-slate-700">{{ __('license_security.lease_history_note') }}</p>
            @if ($leaseObservations === null)
                <p>{{ __('license_security.unavailable') }}</p>
            @else
                <div class="overflow-x-auto">
                    <table class="w-full text-sm">
                        <thead>
                            <tr>
                                @foreach (['platform', 'revision', 'lease_issued', 'lease_expires', 'lease_verified'] as $column)
                                    <th scope="col" class="p-2 text-start">{{ __('license_security.' . $column) }}</th>
                                @endforeach
                            </tr>
                        </thead>
                        <tbody>
                            @forelse ($leaseObservations as $lease)
                                <tr class="border-t border-slate-100">
                                    <td class="p-2">{{ __('license_security.platform_' . $lease['platform']) }}</td>
                                    <td class="p-2">{{ $lease['revision'] }}</td>
                                    <td class="p-2">{{ $lease['issued'] }}</td>
                                    <td class="p-2">{{ $lease['expires'] }}</td>
                                    <td class="p-2">{{ $lease['verified'] ?? __('license_security.unavailable') }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="5" class="p-2">{{ __('license_security.lease_empty') }}</td></tr>
                            @endforelse
                        </tbody>
                    </table>
                </div>
            @endif
        </section>
    @endif

    @if ($canReviewTrials)
        <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
            <h2 class="font-semibold">{{ __('license_security.trial_reviews') }}</h2>
            @if ($trialSummary === null)
                <p>{{ __('license_security.unavailable') }}</p>
            @else
                <dl class="grid grid-cols-2 gap-3">
                    @foreach ($trialSummary as $key => $total)
                        <div><dt class="text-sm text-slate-700">{{ __('license_security.' . $key) }}</dt><dd class="text-lg font-semibold">{{ $total }}</dd></div>
                    @endforeach
                </dl>
            @endif
        </section>
    @endif

    <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">{{ __('license_security.recent_support_events') }}</h2>
        <ul class="divide-y divide-slate-100 text-sm">
            @forelse ($supportEvents as $event)
                <li class="flex flex-wrap gap-x-3 p-2">
                    <span>{{ $event['action'] === null ? __('license_security.unavailable') : __('license_security.action_' . $event['action']) }}</span>
                    <span class="text-slate-700">{{ $event['recorded_at'] === null ? __('license_security.unavailable') : $event['recorded_at'] . ' UTC' }}</span>
                </li>
            @empty
                <li class="p-2 text-slate-700">{{ __('license_security.no_support_events') }}</li>
            @endforelse
        </ul>
    </section>

    <section class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-semibold">{{ __('license_security.audit') }}</h2>
        <div class="overflow-x-auto">
            <table class="w-full table-auto text-start text-sm">
                <thead>
                    <tr class="border-b border-slate-200">
                        <th scope="col" class="p-2 text-start">{{ __('license_security.recorded_utc') }}</th>
                        <th scope="col" class="p-2 text-start">{{ __('license_security.scope') }}</th>
                        <th scope="col" class="p-2 text-start">{{ __('license_security.revision') }}</th>
                        <th scope="col" class="p-2 text-start">{{ __('license_security.edition') }}</th>
                        <th scope="col" class="p-2 text-start">{{ __('license_security.reason') }}</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse ($audits as $event)
                        <tr class="border-b border-slate-100">
                            <td class="p-2">{{ $event['recorded_at'] ?? __('license_security.unavailable') }}</td>
                            <td class="p-2">{{ __('license_security.target_' . $event['target']) }}</td>
                            <td class="p-2">{{ $event['from'] }} → {{ $event['to'] }}</td>
                            <td class="p-2">
                                {{ $event['previous_edition'] ? __('entitlement_admin.edition_' . $event['previous_edition']) : __('license_security.unavailable') }}
                                →
                                {{ $event['new_edition'] ? __('entitlement_admin.edition_' . $event['new_edition']) : __('license_security.unavailable') }}
                            </td>
                            <td class="p-2">{{ $event['reason'] ? __('entitlement_admin.reason_' . $event['reason']) : __('license_security.unavailable') }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="5" class="p-2 text-slate-700">{{ __('license_security.empty') }}</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $audits->links() }}
    </section>
</div>
@endsection
