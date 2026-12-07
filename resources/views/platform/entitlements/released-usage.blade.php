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
