<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ in_array(app()->getLocale(), ['fa', 'ps'], true) ? 'rtl' : 'ltr' }}"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="referrer" content="no-referrer"><title>Darmaltoon — {{ __('license_security.one_time_key') }}</title></head>
<body style="font:16px system-ui;margin:2rem;max-width:50rem">
<h1>{{ __('license_security.one_time_key') }}</h1>
<p>{{ __('license_security.key_copy_warning') }}</p>
@if (isset($expires))
    <p>{{ __('license_security.lease_expires') }}: {{ \Carbon\CarbonImmutable::createFromTimestampUTC($expires)->format('Y-m-d H:i:s') }} UTC</p>
@endif
<p><textarea readonly rows="3" dir="ltr" style="width:100%;font:16px monospace">{{ $key }}</textarea></p>
<p><a href="{{ route('platform.license-security.index', ['subscription_id' => $subscription->id]) }}">{{ __('license_security.title') }}</a></p>
</body></html>
