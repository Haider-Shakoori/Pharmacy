@extends('layouts.pharmacy')

@section('title', __('edition_transition.title'))

@section('content')
<div class="mx-auto max-w-4xl space-y-4">
    <h1 class="text-2xl font-bold">{{ __('edition_transition.title') }}</h1>
    <p class="text-sm">{{ __('edition_transition.notice') }}</p>
    <form method="GET" action="{{ route('pharmacy.subscription.edition-transition.review') }}" class="space-y-2 rounded-xl border p-4">
        <label for="manifest" class="block font-semibold">{{ __('edition_transition.manifest') }}</label>
        <input id="manifest" name="source_manifest_digest" value="{{ $review['source_manifest_digest'] ?? '' }}" pattern="[a-f0-9]{64}" maxlength="64" required class="w-full rounded border p-2 font-mono">
        <button class="rounded bg-slate-700 px-4 py-2 text-white">{{ __('edition_transition.review') }}</button>
    </form>
    @if ($errors->any())
        <div role="alert" class="rounded border border-red-300 p-3 text-red-700">
            @foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach
        </div>
    @endif
    @if ($review !== null)
        <section class="overflow-x-auto rounded-xl border p-4">
            <table class="w-full text-sm">
                <thead><tr><th class="p-2 text-start">{{ __('entitlement_admin.title') }}</th><th class="p-2">{{ __('entitlement_admin.current') }}</th><th class="p-2">{{ __('license_security.proposed') }}</th></tr></thead>
                <tbody>
                    @foreach ($review['current'] as $field => $value)
                        <tr class="border-t">
                            <th scope="row" class="p-2 text-start">{{ $field === 'entitlement_version' ? __('license_security.revision') : __('entitlement_admin.' . $field) }}</th>
                            @foreach (['current', 'proposed'] as $side)
                                @php($cell = $review[$side][$field])
                                <td class="p-2 text-center">
                                    @if ($field === 'edition') {{ __('entitlement_admin.edition_' . $cell) }}
                                    @elseif (is_bool($cell)) {{ __('entitlement_admin.' . ($cell ? 'yes' : 'no')) }}
                                    @elseif (is_array($cell)) {{ implode(', ', $cell) ?: '—' }}
                                    @else {{ $cell }}
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </section>
        <p class="font-semibold">{{ __('edition_transition.customer_decision') }}: {{ __('edition_transition.status_' . $review['decision_status']) }}</p>
        <form method="POST" action="{{ route('pharmacy.subscription.edition-transition.decide') }}" class="space-y-3 rounded-xl border p-4">
            @csrf
            <input type="hidden" name="scope_digest" value="{{ $review['scope_digest'] }}">
            <input type="hidden" name="source_manifest_digest" value="{{ $review['source_manifest_digest'] }}">
            <label for="confirm-password" class="block font-semibold">{{ __('edition_transition.password') }}</label>
            <input id="confirm-password" type="password" name="password" autocomplete="current-password" required maxlength="200" class="w-full rounded border p-2">
            <div class="flex flex-wrap gap-2">
                <button name="decision" value="consent" class="rounded bg-teal-700 px-4 py-2 text-white">{{ __('edition_transition.consent') }}</button>
                <button name="decision" value="withdraw" class="rounded border px-4 py-2">{{ __('edition_transition.withdraw') }}</button>
            </div>
        </form>
    @endif
</div>
@endsection
