@if ($management !== null)
    <section class="space-y-4 rounded-xl border border-slate-200 bg-white p-4" data-license-management>
        <h2 class="font-semibold">{{ __('license_security.management') }}</h2>
        <p class="text-sm text-slate-600">{{ __('license_security.lifecycle_warning') }}</p>
        <div class="flex flex-wrap gap-3 text-sm">
            <span>{{ __('entitlement_admin.status_' . $management['status']) }}</span>
            <span>{{ __('license_security.revision') }}: {{ $management['revision'] }}</span>
            <span>{{ __('license_security.lease_expires') }}: {{ $management['expiry_display'] ?? __('license_security.unavailable') }} UTC</span>
        </div>
        <div class="grid gap-3 lg:grid-cols-2">
            @foreach (['suspend', 'reactivate', 'renew'] as $action)
                @if ($management['can_' . $action])
                    <details class="rounded-lg border p-3">
                        <summary class="cursor-pointer font-semibold">{{ __('license_security.lifecycle_' . $action) }}</summary>
                        <form method="POST" action="{{ route('platform.license-security.lifecycle', $subscriptionScope) }}" class="mt-3 space-y-3 text-sm">
                            @csrf
                            <input type="hidden" name="action" value="{{ $action }}">
                            <input type="hidden" name="request_id" value="{{ (string) \Illuminate\Support\Str::ulid() }}">
                            <input type="hidden" name="expected_status" value="{{ $management['status'] }}">
                            <input type="hidden" name="expected_expiry" value="{{ $management['expiry'] }}">
                            <input type="hidden" name="expected_revision" value="{{ $management['revision'] }}">
                            <input type="hidden" name="expected_license_version" value="{{ $management['license_version'] }}">
                            <input type="hidden" name="expected_lifecycle_revision" value="{{ $management['lifecycle_revision'] }}">
                            @if ($action === 'renew')
                                <input type="hidden" name="expected_term_months" value="{{ $management['term_months'] }}">
                                <p>{{ __('license_security.renewal_term', ['months' => $management['term_months']]) }}</p>
                                @if ($management['renewal_amount'] !== null)
                                    <input type="hidden" name="reason" value="payment_confirmed">
                                    <label class="block">{{ __('license_security.payment_reference') }}
                                        <input name="payment_reference" required minlength="3" maxlength="150" autocomplete="off" class="mt-1 w-full rounded-lg border p-2">
                                    </label>
                                    <label class="block">{{ __('license_security.payment_amount') }} ({{ $management['renewal_currency'] }})
                                        <input name="amount" required inputmode="decimal" value="{{ $management['renewal_amount'] }}" class="mt-1 w-full rounded-lg border p-2">
                                    </label>
                                    <p>{{ __('license_security.verified_payment_only') }}</p>
                                @else
                                    <input type="hidden" name="reason" value="contract_change">
                                    <p>{{ __('license_security.contract_renewal_only') }}</p>
                                @endif
                            @else
                                <label class="block">{{ __('license_security.reason') }}
                                    <select name="reason" required class="mt-1 w-full rounded-lg border p-2">
                                        <option value="">—</option>
                                        @foreach (['customer_request', 'security_incident', 'contract_change'] as $reason)
                                            <option value="{{ $reason }}">{{ __('license_security.reason_' . $reason) }}</option>
                                        @endforeach
                                    </select>
                                </label>
                            @endif
                            <label class="flex items-start gap-2"><input type="checkbox" name="confirm" value="1" required><span>{{ __('license_security.lifecycle_confirm') }}</span></label>
                            <button class="rounded-lg bg-slate-800 px-4 py-2 font-semibold text-white">{{ __('license_security.lifecycle_' . $action) }}</button>
                        </form>
                    </details>
                @endif
            @endforeach
            @if ($management['can_connected'])
                <details class="rounded-lg border p-3">
                    <summary class="cursor-pointer font-semibold">{{ __('license_security.connected_grant') }}</summary>
                    <form method="POST" action="{{ route('platform.license-security.connected-windows-grant', $subscriptionScope) }}" class="mt-3 space-y-3 text-sm">
                        @csrf
                        <p>{{ __('license_security.connected_grant_help') }}</p>
                        <label class="block">{{ __('license_security.installation_id') }}<input name="device_id" maxlength="36" required autocomplete="off" class="mt-1 w-full rounded-lg border p-2"></label>
                        <label class="block">{{ __('license_security.key_algorithm') }}<select name="key_algorithm" required class="mt-1 w-full rounded-lg border p-2"><option value="ecdsa-p256-sha256">ECDSA P-256 SHA-256</option><option value="ed25519">Ed25519</option></select></label>
                        <label class="block">{{ __('license_security.device_public_key') }}<textarea name="public_key" required maxlength="1024" autocomplete="off" class="mt-1 w-full rounded-lg border p-2"></textarea></label>
                        <label class="flex items-start gap-2"><input type="checkbox" name="confirm" value="1" required><span>{{ __('license_security.lifecycle_confirm') }}</span></label>
                        <button class="rounded-lg bg-slate-800 px-4 py-2 font-semibold text-white">{{ __('license_security.connected_grant') }}</button>
                    </form>
                </details>
            @endif
        </div>
        <div class="flex flex-wrap gap-2 text-sm">
            @if ($management['can_support'])
                <a class="rounded-lg border px-3 py-2" href="{{ route('platform.licenses.show', $subscriptionScope) }}">{{ __('license_security.device_support') }}</a>
            @endif
            @if ($management['can_standalone'])
                <a class="rounded-lg border px-3 py-2" href="{{ route('platform.license-security.standalone-allocations', $subscriptionScope) }}">{{ __('license_security.standalone_support') }}</a>
            @endif
            @if ($management['can_edit'])
                <a class="rounded-lg border px-3 py-2" href="{{ route('platform.entitlements.customers.edit', $management['tenant_id']) }}">{{ __('license_security.edit_allowances') }}</a>
            @endif
            @if ($management['can_review'])
                <a class="rounded-lg border px-3 py-2" href="{{ route('platform.entitlements.customers.review-successor', $management['tenant_id']) }}">{{ __('license_security.review_successor') }}</a>
            @endif
        </div>
        @if ($management['can_support'])
            <p class="text-xs text-slate-600">{{ __('license_security.recovery_limits') }}</p>
        @endif
    </section>
@endif
