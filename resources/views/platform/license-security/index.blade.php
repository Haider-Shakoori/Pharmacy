@extends('layouts.platform')

@section('title', __('license_security.title'))

@section('content')
<div class="space-y-6">
    <header>
        <h1 class="text-2xl font-bold">{{ __('license_security.title') }}</h1>
        <p class="mt-2 text-slate-700">{{ __('license_security.description') }}</p>
        @if (config('license_trial_review.enabled') && in_array((string) auth('platform')->id(), config('license_trial_review.admin_ids', []), true))
            <a class="underline" href="{{ route('platform.license-security.trial-reviews.index') }}">Trial eligibility reviews</a>
        @endif
    </header>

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
