@extends('layouts.platform')

@section('title', __('entitlement_admin.title'))

@section('content')
<div class="space-y-6">
    <div>
        <a href="{{ $back }}" class="font-semibold text-teal-700">{{ __('entitlement_admin.back') }}</a>
        <h1 class="mt-2 text-2xl font-bold">{{ __($scope === 'plans' ? 'entitlement_admin.plan_title' : 'entitlement_admin.customer_title') }}</h1>
        <p class="text-slate-700">{{ $label }}</p>
    </div>
    @if (session('success'))
        <p role="status" class="rounded-xl bg-green-50 p-4 text-green-900">{{ session('success') }}</p>
    @endif
    @if ($errors->any())
        <ul role="alert" class="rounded-xl bg-red-50 p-4 text-red-900">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif
    <section data-entitlement-status class="space-y-2 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="font-bold">{{ __('entitlement_admin.current') }}</h2>
        @if ($current)
            <p>{{ __('entitlement_admin.saved_contract', ['edition' => __('entitlement_admin.edition_'.$current['edition']), 'version' => $current['entitlement_version']]) }}</p>
        @else
            <p>{{ __($scope === 'plans' ? 'entitlement_admin.no_template' : 'entitlement_admin.legacy') }}</p>
        @endif
        <p>{{ __('entitlement_admin.not_enforced') }}</p>
        @if ($health)
            <p>{{ __('entitlement_admin.effective_status') }}: {{ __('entitlement_admin.status_'.$health['effective']) }}</p>
            <p>{{ __('entitlement_admin.status') }}: {{ __('entitlement_admin.status_'.$health['status']) }} · {{ __('entitlement_admin.expires') }}: {{ $health['ends'] ?? __('entitlement_admin.unavailable') }}</p>
        @endif
    </section>
    @if ($scope === 'customers')
        <section data-released-quota-usage class="overflow-x-auto rounded-xl border border-slate-200 bg-white p-4">
            <h2 class="font-bold">{{ __('released_quota.title') }}</h2>
            @if ($releasedUsage)
                <p class="text-sm text-slate-700">{{ __('released_quota.revision', ['revision' => $releasedUsage['revision']]) }}</p>
                <table class="mt-2 w-full text-sm">
                    <thead>
                        <tr>
                            <th scope="col" class="text-start">{{ __('released_quota.resource') }}</th>
                            <th scope="col">{{ __('released_quota.used') }}</th>
                            <th scope="col">{{ __('released_quota.limit') }}</th>
                            <th scope="col">{{ __('released_quota.remaining') }}</th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($releasedUsage['resources'] as $resource => $row)
                            <tr>
                                <th scope="row" class="text-start">{{ __('entitlement_admin.'.$resource) }}</th>
                                <td class="text-center">{{ $row['used'] ?? __('entitlement_admin.unavailable') }}</td>
                                <td class="text-center">{{ $row['limit'] }}</td>
                                <td class="text-center">
                                    @if ($row['over_by'] > 0)
                                        <span class="font-semibold text-red-800">{{ __('released_quota.over', ['count' => $row['over_by']]) }}</span>
                                    @else
                                        {{ $row['remaining'] ?? __('entitlement_admin.unavailable') }}
                                    @endif
                                </td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
                @if ($releasedUsage['reserved_lan'] !== null)
                    <p class="mt-2 text-sm text-slate-700">{{ __('released_quota.lan_reserved', ['count' => $releasedUsage['reserved_lan']]) }}</p>
                @endif
            @else
                <p class="text-sm">{{ __('released_quota.unverified') }}</p>
            @endif
        </section>
    @endif
    <form method="POST" action="{{ $action }}" class="space-y-4 rounded-xl border border-slate-200 bg-white p-4">
        @csrf
        @method('PUT')
        <input type="hidden" name="revision" value="{{ old('revision', $current['entitlement_version'] ?? 0) }}">
        <p>{{ __($scope === 'plans' ? 'entitlement_admin.plan_help' : 'entitlement_admin.customer_help') }}</p>
        <label class="block">
            <span class="font-semibold">{{ __('entitlement_admin.edition') }}</span>
            <select name="edition" required class="mt-1 block rounded-lg border border-slate-300 p-2">
                <option value="">{{ __('entitlement_admin.select') }}</option>
                @foreach (\App\Enums\SubscriptionEdition::cases() as $edition)
                    <option value="{{ $edition->value }}" @selected(old('edition', $proposal['edition'] ?? '') === $edition->value)>{{ __('entitlement_admin.edition_'.$edition->value) }}</option>
                @endforeach
            </select>
        </label>
        <p class="text-sm text-slate-700">{{ __('entitlement_admin.channel_hint') }}</p>
        <div class="grid gap-4 md:grid-cols-2">
            @foreach (\App\Http\Requests\Platform\SaveEntitlementConfigurationRequest::CHANNELS as $field)
                <label class="block">
                    <span class="font-semibold">{{ __('entitlement_admin.'.$field) }}</span>
                    <select name="{{ $field }}" required class="mt-1 block rounded-lg border border-slate-300 p-2">
                        <option value="0" @selected((int) old($field, $proposal[$field] ?? false) === 0)>{{ __('entitlement_admin.no') }}</option>
                        <option value="1" @selected((int) old($field, $proposal[$field] ?? false) === 1)>{{ __('entitlement_admin.yes') }}</option>
                    </select>
                </label>
            @endforeach
            @foreach (\App\Http\Requests\Platform\SaveEntitlementConfigurationRequest::LIMITS as $field)
                <label class="block">
                    <span class="font-semibold">{{ __('entitlement_admin.'.$field) }}</span>
                    <input class="mt-1 block rounded-lg border border-slate-300 p-2" type="number" step="1"
                        min="{{ $field === 'max_active_users' ? 1 : 0 }}"
                        max="{{ $field === 'offline_verification_seconds' ? 604800 : 2147483647 }}"
                        name="{{ $field }}" required
                        value="{{ old($field, $proposal[$field] ?? ($field === 'max_active_users' ? 1 : 0)) }}">
                    @if ($usage !== null && array_key_exists($field, $usage))
                        <span class="block text-sm text-slate-600">{{ __('entitlement_admin.activated', ['count' => $usage[$field]]) }}</span>
                    @elseif ($usage !== null && $field !== 'offline_verification_seconds')
                        <span class="block text-sm text-slate-600">{{ __('entitlement_admin.unavailable') }}</span>
                    @endif
                </label>
            @endforeach
        </div>
        <label class="block">
            <span class="font-semibold">{{ __('entitlement_admin.features') }}</span>
            <input class="mt-1 block w-full rounded-lg border border-slate-300 p-2" maxlength="2048" name="features" value="{{ old('features', implode(', ', $proposal['features'] ?? [])) }}">
            <span class="text-sm text-slate-700">{{ __('entitlement_admin.feature_hint') }}</span>
        </label>
        <label class="block">
            <span class="font-semibold">{{ __('entitlement_admin.reason') }}</span>
            <select name="reason" required class="mt-1 block rounded-lg border border-slate-300 p-2">
                <option value="">{{ __('entitlement_admin.select') }}</option>
                @foreach (\App\Http\Requests\Platform\SaveEntitlementConfigurationRequest::REASONS as $reason)
                    <option value="{{ $reason }}" @selected(old('reason') === $reason)>{{ __('entitlement_admin.reason_'.$reason) }}</option>
                @endforeach
            </select>
        </label>
        <label class="block">
            <input type="checkbox" name="confirmed" value="1" required>
            <span>{{ __('entitlement_admin.confirm') }}</span>
        </label>
        <button class="rounded-lg bg-teal-700 px-4 py-2 font-bold text-white" type="submit">{{ __('entitlement_admin.save') }}</button>
    </form>
</div>
@endsection
