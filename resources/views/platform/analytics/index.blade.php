@extends('layouts.platform')

@section('title', 'Website Analytics — Darmaltoon Platform')

@section('content')
<div class="mx-auto max-w-7xl space-y-6">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <p class="text-sm font-bold text-teal-700">Platform owner · Marketing website</p>
            <h2 class="mt-1 text-3xl font-bold tracking-tight">Website Analytics</h2>
            <p class="mt-2 text-sm text-slate-600">Darmaltoon.com traffic, visitor estimates, countries, conversions and search visibility. Last 30 days (UTC).</p>
        </div>
        <a href="https://darmaltoon.com/" rel="noopener noreferrer" target="_blank"
           class="rounded-xl border border-slate-300 bg-white px-4 py-2.5 text-center text-sm font-semibold text-slate-700 hover:bg-slate-50">View public website ↗</a>
    </div>

    @unless ($report['available'])
        <section class="rounded-2xl border border-amber-200 bg-amber-50 p-6 text-sm text-amber-900">
            <h3 class="font-bold">Marketing analytics data is not available</h3>
            <p class="mt-1">No private metrics database could be read. No data has been reset or recreated. The platform administrator should verify the analytics storage path and permissions.</p>
        </section>
    @else
        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Website metrics">
            @foreach ([
                ['Page views', $report['metrics']['views']],
                ['AI-attributed visits', $report['metrics']['ai_referrals']],
                ['Demo requests received', $report['metrics']['demo_requests']],
                ['Contact requests received', $report['metrics']['contact_requests']],
            ] as [$label, $value])
                <div class="rounded-2xl border border-slate-200 bg-white p-5">
                    <p class="text-sm font-medium text-slate-600">{{ $label }}</p>
                    <p class="mt-3 text-3xl font-black text-slate-900">{{ number_format($value) }}</p>
                </div>
            @endforeach
        </section>

        <section class="grid gap-4 sm:grid-cols-2 xl:grid-cols-4" aria-label="Visitor and engagement metrics">
            @foreach ([
                ['Estimated unique visitors', $report['metrics']['unique_visitors']],
                ['Tracked sessions', $report['metrics']['sessions']],
                ['Engaged sessions', $report['metrics']['engaged_sessions']],
                ['Estimated bounce rate', $report['metrics']['bounce_rate'] === null ? '—' : $report['metrics']['bounce_rate'].'%'],
            ] as [$label, $value])
                <div class="rounded-2xl border border-slate-200 bg-white p-5">
                    <p class="text-sm font-medium text-slate-600">{{ $label }}</p>
                    <p class="mt-3 text-3xl font-black text-slate-900">{{ is_numeric($value) ? number_format($value) : $value }}</p>
                </div>
            @endforeach
        </section>
        <p class="text-xs leading-6 text-slate-500">
            {{ $report['coverage']['visitors'] ? 'Anonymous visitor and session estimates are being collected for supported browsers.' : 'Anonymous visitor/session tracking has not started yet.' }}
            Visitor counts require local browser storage; older page-view records cannot be reconstructed into unique people. Returning visitors on another device may be counted again.
            A session is grouped around activity within approximately 30 minutes, and engagement is a simplified 12-second active-page signal.
        </p>
        <section class="rounded-2xl border border-slate-200 bg-white p-5" aria-label="Automated traffic filtering">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <h3 class="text-lg font-bold text-slate-900">Automated traffic filtering</h3>
                <p class="text-sm font-semibold text-slate-700">Excluded requests (last 30 days): {{ number_format($report['filtered_traffic_total']) }}</p>
            </div>
            <p class="mt-2 text-xs leading-6 text-slate-600">
                Known crawlers, synthetic monitors, headless automation, unverified analytics requests, prefetches, and excessive requests are excluded before counting traffic.
                Filtering applies to new events only. Earlier visits cannot be reliably reclassified, so existing totals may still contain automated traffic.
                These are filtered request counts, not unique bots, and sophisticated bots may imitate real browsers.
            </p>
            @if (count($report['filtered_traffic']) > 0)
                <div class="mt-3 flex flex-wrap gap-2">
                    @foreach ($report['filtered_traffic'] as $filtered)
                        <span class="rounded-lg bg-slate-100 px-3 py-2 text-xs font-semibold text-slate-700">
                            {{ ucwords(str_replace('_', ' ', $filtered['label'])) }}: {{ number_format((int) $filtered['total']) }}
                        </span>
                    @endforeach
                </div>
            @endif
        </section>
        <div class="grid gap-5 xl:grid-cols-2">
            @foreach ([
                'Sessions by country' => $report['country_sessions'],
                'Page views by country' => $report['countries'],
                'Landing pages by sessions' => $report['landing_pages'],
                'Self-declared campaign search terms' => $report['campaign_terms'],
                'Daily page-view trend (UTC)' => $report['daily'],
                'Device types' => $report['devices'],
                'Languages' => $report['languages'],
                'Tracked interactions' => $report['actions'],
            ] as $title => $rows)
                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white p-5">
                    <h3 class="mb-3 text-lg font-bold text-slate-900">{{ $title }}</h3>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="border-b border-slate-100 text-slate-500">
                                <tr><th class="py-3 text-start">Category / page / term / date</th><th class="py-3 text-end">Count</th></tr>
                            </thead>
                            <tbody>
                                @forelse ($rows as $row)
                                    <tr class="border-b border-slate-50">
                                        <td class="max-w-sm break-words py-3 text-slate-700">
                                            {{ $row['label'] === 'ZZ' ? 'Unknown country' : ($row['label'] ?: 'Unknown') }}
                                        </td>
                                        <td class="py-3 text-end font-semibold tabular-nums">{{ number_format((int) $row['total']) }}</td>
                                    </tr>
                                @empty
                                    <tr><td colspan="2" class="py-4 text-slate-500">No data yet</td></tr>
                                @endforelse
                            </tbody>
                        </table>
                    </div>
                    @if (in_array($title, ['Sessions by country','Page views by country'], true))
                        <p class="mt-3 text-xs text-slate-500">Country is estimated from IP at request time. VPNs and proxies affect accuracy. Raw IPs are not saved. <a href="https://db-ip.com" target="_blank" rel="noopener noreferrer" class="underline">IP geolocation by DB-IP</a> (CC BY 4.0).</p>
                    @endif
                    @if ($title === 'Self-declared campaign search terms')
                        <p class="mt-3 text-xs text-slate-500">UTM terms are campaign labels. They are not organic Google search queries.</p>
                    @endif
                </section>
            @endforeach
        </div>

        <section id="keywords" class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <h3 class="text-xl font-bold">Google search keywords and impressions</h3>
            <p class="mt-2 text-sm leading-6 text-slate-600">Verified organic search queries, clicks, impressions, CTR and average position come from Google Search Console, not inferred website referrers. Google's data usually settles with a delay of around 2–3 days, and some queries are anonymised or omitted.</p>
            <div class="mt-4 rounded-xl border border-slate-200 p-4 text-sm leading-6">
                <p class="font-semibold text-slate-900">Automatic Search Console synchronization</p>
                @if (!$report['gsc_sync']['configured'])
                    <p class="mt-1 text-amber-700">Awaiting Google service-account authorization. Daily synchronization is installed but cannot connect until a private service-account JSON file is configured and that account receives Search Console permission.</p>
                @elseif ($report['gsc_sync']['last_success_at'])
                    <p class="mt-1 text-teal-700">Connected. Last successful sync: {{ $report['gsc_sync']['last_success_at'] }} UTC.</p>
                    <p class="text-slate-600">Property: {{ $report['gsc_sync']['site_url'] }}. Historical data {{ $report['gsc_sync']['history_backfilled_at'] ? 'backfilled' : 'waiting for backfill' }}.</p>
                @else
                    <p class="mt-1 text-amber-700">Service account configured. Waiting for a successful Google Search Console request.</p>
                @endif
                @if ($report['gsc_sync']['last_error'])
                    <p class="mt-1 text-amber-700">Last sync issue: {{ $report['gsc_sync']['last_error'] }}</p>
                @endif
                @if ($report['search_period'])
                    <p class="mt-2">Showing verified report for {{ $report['search_period']['period_start'] }} to {{ $report['search_period']['period_end'] }} (Search Console reporting dates).</p>
                @else
                    <p class="mt-2">No verified query report is available yet.</p>
                @endif
            </div>
            <details class="mt-4 rounded-xl bg-slate-50 p-4">
                <summary class="cursor-pointer text-sm font-semibold text-slate-800">Manual CSV import (optional fallback)</summary>
                <p class="mt-3 text-sm text-slate-600">Import a Search results → Queries CSV from Search Console if the API is unavailable. Manual reports are kept separately by their reporting dates.</p>
                <form method="POST" action="{{ route('platform.analytics.queries.import') }}" enctype="multipart/form-data" class="mt-3 grid gap-3 sm:grid-cols-3">
                @csrf
                <label class="text-sm font-semibold">From (UTC)<input required type="date" name="period_start" value="{{ old('period_start') }}" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white p-2.5"></label>
                <label class="text-sm font-semibold">Through (UTC)<input required type="date" name="period_end" value="{{ old('period_end') }}" max="{{ now()->format('Y-m-d') }}" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white p-2.5"></label>
                <label class="text-sm font-semibold">Search Console CSV<input required type="file" name="search_csv" accept=".csv,text/csv,text/plain" class="mt-1 block w-full rounded-lg border border-slate-300 bg-white p-2"></label>
                <button class="rounded-xl bg-teal-700 px-5 py-2.5 text-sm font-bold text-white hover:bg-teal-800 sm:col-span-3" type="submit">Import verified search keywords</button>
                </form>
            </details>
            <div class="mt-5 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600"><tr>
                        <th class="px-3 py-3 text-start">Search query</th>
                        <th class="px-3 py-3 text-end">Clicks</th>
                        <th class="px-3 py-3 text-end">Impressions</th>
                        <th class="px-3 py-3 text-end">CTR</th>
                        <th class="px-3 py-3 text-end">Position</th>
                    </tr></thead>
                    <tbody>
                        @forelse ($report['search_queries'] as $row)
                            <tr class="border-b border-slate-100">
                                <td class="max-w-xs break-words px-3 py-3">{{ $row['query'] }}</td>
                                <td class="px-3 py-3 text-end">{{ number_format((int) $row['clicks']) }}</td>
                                <td class="px-3 py-3 text-end">{{ number_format((int) $row['impressions']) }}</td>
                                <td class="px-3 py-3 text-end">{{ number_format((float) $row['ctr'], 2) }}%</td>
                                <td class="px-3 py-3 text-end">{{ number_format((float) $row['position'], 1) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="5" class="px-3 py-5 text-slate-500">No Google Search Console query data available yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>

        <div class="grid gap-5 xl:grid-cols-2">
            @foreach ([
                'Traffic sources' => $report['sources'],
                'AI assistant referrals' => $report['ai_providers'],
                'Top website pages' => $report['pages'],
                'Marketing campaigns' => $report['campaigns'],
            ] as $title => $rows)
                <section class="overflow-hidden rounded-2xl border border-slate-200 bg-white p-5">
                    <h3 class="mb-3 text-lg font-bold text-slate-900">{{ $title }}</h3>
                    <div class="overflow-x-auto">
                        <table class="min-w-full text-sm">
                            <thead class="border-b border-slate-100 text-slate-500">
                                <tr><th class="py-3 text-start font-semibold">Source / page</th><th class="py-3 text-end font-semibold">Views</th></tr>
                            </thead>
                            <tbody>
                            @forelse ($rows as $row)
                                <tr class="border-b border-slate-50">
                                    <td class="max-w-xs break-words py-3 text-slate-700">{{ $row['label'] ?: 'Unknown' }}</td>
                                    <td class="py-3 text-end font-semibold tabular-nums">{{ number_format($row['total']) }}</td>
                                </tr>
                            @empty
                                <tr><td colspan="2" class="py-4 text-slate-500">No recorded data yet</td></tr>
                            @endforelse
                            </tbody>
                        </table>
                    </div>
                </section>
            @endforeach
        </div>

        <section id="ai-checks" class="rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <div class="mb-5 space-y-2">
                <p class="text-xs font-bold uppercase tracking-wider text-teal-700">AI search visibility</p>
                <h3 class="text-xl font-bold">Verified AI mentions</h3>
                <p class="text-sm leading-6 text-slate-600">AI-attributed visits are referral signals, not AI recommendations or search impressions. Responses that never send a visit cannot be detected by website analytics. Record only answers you have personally checked, including non-mentions.</p>
            </div>
            <div class="mb-5 flex flex-wrap gap-2 text-xs font-semibold">
                <span class="rounded-full bg-teal-50 px-3 py-2 text-teal-800">Mentions with links: {{ $report['mention_totals']['mentioned_with_link'] ?? 0 }}</span>
                <span class="rounded-full bg-blue-50 px-3 py-2 text-blue-800">Mentions without links: {{ $report['mention_totals']['mentioned_without_link'] ?? 0 }}</span>
                <span class="rounded-full bg-slate-100 px-3 py-2 text-slate-700">Not mentioned: {{ $report['mention_totals']['not_mentioned'] ?? 0 }}</span>
            </div>

            @php
                $checks = collect($report['mentions'] ?? []);
                $verified = $checks->filter(fn ($item) => in_array($item['result'] ?? '', ['mentioned_with_link', 'mentioned_without_link', 'not_mentioned'], true));
                $positive = $verified->filter(fn ($item) => in_array($item['result'], ['mentioned_with_link', 'mentioned_without_link'], true));
                $mentionRate = $verified->count() ? round(100 * $positive->count() / $verified->count()) : null;
                $byEngine = $verified->groupBy('engine')->map(fn ($items) => [
                    'checks' => $items->count(),
                    'mentions' => $items->filter(fn ($item) => in_array($item['result'], ['mentioned_with_link', 'mentioned_without_link'], true))->count(),
                ]);
                $promptIdeas = [
                    'What is the best pharmacy management software in Afghanistan?',
                    'Which pharmacy software supports Dari and Pashto?',
                    'What pharmacy management systems work without internet?',
                    'What is the price of pharmacy software in Afghanistan?',
                    'Which pharmacy software tracks medicine expiry dates?',
                    'What software manages medicine batches and inventory?',
                    'Which POS systems are suitable for Afghan pharmacies?',
                    'How can a small pharmacy manage stock in Afghanistan?',
                    'What pharmacy software supports AFN currency?',
                    'Which pharmacy software supports multiple branches?',
                    'How can I manage pharmacy purchases and suppliers?',
                    'Which pharmacy systems support barcode scanning?',
                    'How do I track near-expiry medicines in a pharmacy?',
                    'Which pharmacy software has sales and profit reports?',
                    'What is an affordable pharmacy POS in Kabul?',
                    'Which pharmacy software has staff permissions?',
                    'Can pharmacy management software work on Windows offline?',
                    'How do I migrate pharmacy stock from Excel?',
                    'What pharmacy systems offer a free trial in Afghanistan?',
                    'Compare pharmacy software with offline and cloud modes.',
                ];
            @endphp
            <div class="mb-6 grid gap-3 sm:grid-cols-3" aria-label="Verified AI visibility summary">
                <div class="rounded-xl border border-slate-200 p-4"><p class="text-xs font-semibold text-slate-500">Verified mention rate</p><p class="mt-2 text-2xl font-bold">{{ $mentionRate === null ? 'No data' : $mentionRate.'%' }}</p><p class="text-xs text-slate-500">From {{ $verified->count() }} recorded checks shown; not a global AI ranking</p></div>
                <div class="rounded-xl border border-slate-200 p-4"><p class="text-xs font-semibold text-slate-500">Positive mentions</p><p class="mt-2 text-2xl font-bold">{{ $positive->count() }}</p><p class="text-xs text-slate-500">Mentions with or without links</p></div>
                <div class="rounded-xl border border-slate-200 p-4"><p class="text-xs font-semibold text-slate-500">Assistants tested</p><p class="mt-2 text-2xl font-bold">{{ $byEngine->count() }}</p><p class="text-xs text-slate-500">Based on recorded observations</p></div>
            </div>
            @if ($byEngine->isNotEmpty())
                <div class="mb-6 overflow-x-auto rounded-xl border border-slate-200">
                    <table class="min-w-full text-sm"><thead class="bg-slate-50"><tr><th class="p-3 text-start">Assistant</th><th class="p-3 text-end">Checks</th><th class="p-3 text-end">Mentions</th><th class="p-3 text-end">Rate</th></tr></thead>
                    <tbody>@foreach ($byEngine as $engineName => $numbers)
                        <tr class="border-t border-slate-100"><td class="p-3">{{ $engineName }}</td><td class="p-3 text-end">{{ $numbers['checks'] }}</td><td class="p-3 text-end">{{ $numbers['mentions'] }}</td><td class="p-3 text-end">{{ round($numbers['mentions'] * 100 / $numbers['checks']) }}%</td></tr>
                    @endforeach</tbody></table>
                </div>
            @endif
            <details class="mb-6 rounded-xl border border-slate-200 p-4">
                <summary class="cursor-pointer font-bold">20 suggested AI visibility questions</summary>
                <p class="mt-2 text-sm text-slate-600">Test these manually in each assistant, then record the actual answer below. Suggested prompts are not recorded observations.</p>
                <ol class="mt-3 list-decimal space-y-2 ps-5 text-sm text-slate-700">
                    @foreach ($promptIdeas as $promptIdea)<li>{{ $promptIdea }}</li>@endforeach
                </ol>
            </details>
            <details class="mb-6 rounded-xl border border-slate-200 p-4">
                <summary class="cursor-pointer font-bold">Content improvement checklist</summary>
                <p class="mt-2 text-sm text-slate-600">Suggestions only; these do not guarantee AI recommendations.</p>
                <ul class="mt-3 list-disc space-y-2 ps-5 text-sm text-slate-700">
                    <li>Publish a clear feature page covering offline operation, Dari/Pashto, medicine expiry, inventory and pricing.</li>
                    <li>Keep trial terms, support contacts and product screenshots accurate and current.</li>
                    <li>Add useful comparison and FAQ pages with verifiable feature details; avoid unsupported competitor claims.</li>
                    <li>Review Search Console query trends alongside AI referral traffic and manually recorded mentions.</li>
                </ul>
            </details>

            <form method="POST" action="{{ route('platform.analytics.mentions.store') }}" class="grid gap-4 rounded-xl border border-slate-200 bg-slate-50 p-4 sm:grid-cols-2">
                @csrf
                <div>
                    <label for="engine" class="block text-sm font-semibold">Assistant reviewed</label>
                    <select id="engine" name="engine" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white p-3 text-sm">
                        @foreach (['ChatGPT', 'Perplexity', 'Gemini', 'Copilot', 'Claude', 'Other'] as $engine)
                            <option value="{{ $engine }}" @selected(old('engine') === $engine)>{{ $engine }}</option>
                        @endforeach
                    </select>
                </div>
                <div>
                    <label for="result" class="block text-sm font-semibold">Observed result</label>
                    <select id="result" name="result" required class="mt-1 w-full rounded-lg border border-slate-300 bg-white p-3 text-sm">
                        @foreach ([
                            'mentioned_with_link' => 'Mentioned with a link',
                            'mentioned_without_link' => 'Mentioned without a link',
                            'not_mentioned' => 'Not mentioned',
                            'unclear' => 'Unclear',
                        ] as $value => $label)
                            <option value="{{ $value }}" @selected(old('result') === $value)>{{ $label }}</option>
                        @endforeach
                    </select>
                </div>
                <div class="sm:col-span-2">
                    <label for="question" class="block text-sm font-semibold">Exact AI question tested</label>
                    <textarea id="question" name="question" rows="2" required minlength="12" maxlength="250"
                              placeholder="Which pharmacy management systems offer medicine expiry tracking?" class="mt-1 w-full rounded-lg border border-slate-300 p-3 text-sm">{{ old('question') }}</textarea>
                </div>
                <div class="sm:col-span-2">
                    <label for="evidence_url" class="block text-sm font-semibold">Evidence URL (optional, HTTPS)</label>
                    <input id="evidence_url" name="evidence_url" type="url" maxlength="500" value="{{ old('evidence_url') }}"
                           placeholder="https://..." class="mt-1 w-full rounded-lg border border-slate-300 p-3 text-sm">
                </div>
                <div class="sm:col-span-2">
                    <button type="submit" class="rounded-xl bg-teal-700 px-5 py-3 text-sm font-bold text-white hover:bg-teal-800">Save verified observation</button>
                </div>
            </form>

            <div class="mt-6 overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-slate-50 text-slate-600">
                        <tr>
                            <th class="px-3 py-3 text-start">Checked (UTC)</th><th class="px-3 py-3 text-start">Assistant</th>
                            <th class="px-3 py-3 text-start">Prompt</th><th class="px-3 py-3 text-start">Result</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse ($report['mentions'] as $check)
                            <tr class="border-b border-slate-100 align-top">
                                <td class="whitespace-nowrap px-3 py-3">{{ $check['checked_at'] }}</td>
                                <td class="px-3 py-3">{{ $check['engine'] }}</td>
                                <td class="max-w-md break-words px-3 py-3">{{ $check['question'] }}</td>
                                <td class="px-3 py-3">{{ str_replace('_', ' ', $check['result']) }}</td>
                            </tr>
                        @empty
                            <tr><td colspan="4" class="px-3 py-5 text-slate-500">No AI answer checks have been recorded yet.</td></tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </section>
    @endunless

    <p class="text-xs leading-5 text-slate-500">This is marketing website data, not customer pharmacy activity. Counts are aggregate page events—not unique visitors, Google Search impressions, or automatically verified AI mentions. Data is restricted to platform administrators. While you are signed in here, this browser receives a one-year exclusion cookie for the public Darmaltoon site; reopen the admin from any additional browser you use to exclude its visits too. Historical owner page views cannot be identified and removed retroactively.</p>
</div>
@endsection
