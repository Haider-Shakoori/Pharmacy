@extends('layouts.platform')

@section('title', __('license_security.review_successor'))

@section('content')
<div class="mx-auto max-w-5xl space-y-4">
    <a class="font-semibold text-teal-700" href="{{ route('platform.license-security.index', ['subscription_id' => $subscription->id]) }}">{{ __('license_security.title') }}</a>
    <h1 class="text-2xl font-bold">{{ __('license_security.review_successor') }}</h1>
    <p class="text-sm text-slate-700">{{ __('license_security.successor_warning') }}</p>
    <section class="overflow-x-auto rounded-xl border border-slate-200 bg-white p-4">
        <table class="w-full text-sm">
            <thead><tr><th class="p-2 text-start">{{ __('entitlement_admin.title') }}</th><th class="p-2 text-start">{{ __('entitlement_admin.current') }}</th><th class="p-2 text-start">{{ __('license_security.proposed') }}</th></tr></thead>
            <tbody>
                @foreach (['entitlement_version', 'edition', ...\App\Http\Requests\Platform\SaveEntitlementConfigurationRequest::CHANNELS, ...\App\Http\Requests\Platform\SaveEntitlementConfigurationRequest::LIMITS, 'features'] as $field)
                    <tr class="border-t border-slate-200">
                        <th scope="row" class="p-2 text-start">{{ $field === 'entitlement_version' ? __('license_security.revision') : __('entitlement_admin.' . $field) }}</th>
                        @foreach (['current', 'proposed'] as $side)
                            @php($value = $review[$side][$field])
                            <td class="p-2 {{ $review['current'][$field] !== $review['proposed'][$field] ? 'font-semibold' : '' }}">
                                @if ($field === 'edition') {{ __('entitlement_admin.edition_' . $value) }}
                                @elseif (is_bool($value)) {{ __('entitlement_admin.' . ($value ? 'yes' : 'no')) }}
                                @elseif (is_array($value)) {{ implode(', ', $value) ?: '—' }}
                                @else {{ $value }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
    </section>
    <section data-successor-impact class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        <h2 class="text-lg font-bold">{{ __('license_security.impact_title') }}</h2>
        <table class="w-full text-sm">
            <thead><tr><th class="p-2 text-start">{{ __('released_quota.resource') }}</th><th class="p-2 text-start">{{ __('released_quota.used') }}</th><th class="p-2 text-start">{{ __('license_security.proposed') }}</th></tr></thead>
            <tbody>
                @foreach ($review['impact']->resources as $resource => $row)
                    <tr class="border-t border-slate-200">
                        <th scope="row" class="p-2 text-start">{{ __('entitlement_admin.' . $resource) }}</th>
                        <td class="p-2">{{ $row['observed'] ?? __('license_security.unavailable') }}</td>
                        <td class="p-2">
                            {{ $row['proposed'] }}
                            @if ($row['observed'] !== null && $row['observed'] > $row['proposed'])
                                <span class="font-semibold text-red-700">{{ __('released_quota.over', ['count' => $row['observed'] - $row['proposed']]) }}</span>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </tbody>
        </table>
        @if ($review['impact']->accessLosses || $review['impact']->featureLosses || $review['impact']->offlineVerificationReduced)
            <dl class="space-y-2 text-sm">
                @if ($review['impact']->accessLosses)
                    <div><dt class="font-semibold">{{ __('edition_transition.access_losses') }}</dt><dd>{{ implode(', ', $review['impact']->accessLosses) }}</dd></div>
                @endif
                @if ($review['impact']->featureLosses)
                    <div><dt class="font-semibold">{{ __('edition_transition.feature_losses') }}</dt><dd>{{ implode(', ', $review['impact']->featureLosses) }}</dd></div>
                @endif
                @if ($review['impact']->offlineVerificationReduced)
                    <div><dt class="font-semibold">{{ __('edition_transition.offline_reduced') }}</dt></div>
                @endif
            </dl>
        @endif
        @if ($review['impact']->requiresDataMigrationReview || $review['topology_changed'])
            <p class="text-sm text-amber-800">{{ __('license_security.impact_migration') }}</p>
            <form method="GET" action="{{ route('platform.entitlements.customers.review-successor', $tenant) }}" class="space-y-2">
                <label for="migration-manifest" class="block text-sm font-semibold">{{ __('edition_transition.manifest') }}</label>
                <input id="migration-manifest" name="source_manifest_digest" pattern="[a-f0-9]{64}" maxlength="64" required value="{{ $review['source_manifest_digest'] }}" class="w-full rounded border border-slate-300 p-2 font-mono text-sm">
                <button class="rounded bg-slate-700 px-3 py-2 text-sm font-semibold text-white">{{ __('edition_transition.review') }}</button>
            </form>
            @if ($review['migration_review'] !== null)
                <dl class="divide-y divide-slate-200 text-sm">
                    <div class="flex justify-between gap-3 py-2"><dt>{{ __('edition_transition.customer_decision') }}</dt><dd>{{ __('edition_transition.status_' . $review['migration_review']['customer_decision']) }}</dd></div>
                    @foreach ($review['migration_review']['standalone_device_assertions'] as $state => $count)
                        <div class="flex justify-between gap-3 py-2"><dt>{{ __('edition_transition.device_' . $state) }}</dt><dd>{{ $count }}</dd></div>
                    @endforeach
                    @foreach ($review['migration_review']['administrative_attestations'] as $kind => $status)
                        <div class="flex justify-between gap-3 py-2"><dt>{{ __('edition_transition.gate_' . $kind) }}</dt><dd>{{ __('edition_transition.status_' . $status) }}</dd></div>
                    @endforeach
                </dl>
                <p class="text-sm">{{ __('edition_transition.attestation_warning') }}</p>
            @endif
        @endif
        <p class="font-semibold {{ $review['publishable'] ? 'text-teal-800' : 'text-red-700' }}">
            {{ __('license_security.' . ($review['publishable'] ? 'impact_ready' : 'impact_blocked')) }}
        </p>
    </section>
    @if ($review['publishable'])
    <form method="POST" action="{{ route('platform.entitlements.customers.publish-successor', $tenant) }}" class="space-y-3 rounded-xl border border-slate-200 bg-white p-4">
        @csrf
        @foreach (['publication_id', 'prior_revision', 'review_digest', 'plan_digest'] as $field)
            <input type="hidden" name="{{ $field }}" value="{{ $review[$field] }}">
        @endforeach
        <label class="flex items-start gap-2"><input type="checkbox" name="confirmed" value="1" required><span>{{ __('license_security.successor_confirm') }}</span></label>
        <button class="rounded-lg bg-teal-700 px-4 py-2 font-bold text-white">{{ __('license_security.publish_successor') }}</button>
    </form>
    @endif
</div>
@endsection
