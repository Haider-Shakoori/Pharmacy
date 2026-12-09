@extends('layouts.platform')

@section('title', 'Trial eligibility review')

@section('content')
<div class="space-y-4">
    <h1 class="text-2xl font-bold">Trial eligibility review</h1>
    <p>Review verified device reuse and reused registration aliases. Approval does not restart or extend a pharmacy's existing trial. An unused approval expires after 24 hours.</p>
    @foreach ($reviews as $review)
        <section class="rounded-xl border bg-white p-4 space-y-2">
            <div class="font-semibold">{{ $review->kind }} — {{ $review->status }}</div>
            <div class="text-sm">Tenant: {{ $review->tenant_id }} · Review: {{ $review->id }}</div>
            @if (in_array($review->status, ['pending', 'rejected'], true))
                <form action="{{ route('platform.license-security.trial-reviews.decide', $review->id) }}" method="POST" class="space-y-2">
                    @csrf
                    <select name="decision" required><option value="approved">Approve scoped exception</option><option value="rejected">Reject</option></select>
                    <select name="reason" required><option value="verified_distinct_pharmacy">Verified distinct pharmacy</option><option value="verified_device_transfer">Verified device transfer</option><option value="insufficient_evidence">Insufficient evidence</option></select>
                    <label><input type="checkbox" name="confirm" value="1" required> I confirm this reviewed exception decision.</label>
                    <button type="submit" class="rounded bg-slate-800 text-white px-3 py-2">Record decision</button>
                </form>
            @endif
        </section>
    @endforeach
    {{ $reviews->links() }}
</div>
@endsection
