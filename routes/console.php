<?php

use App\Services\Marketing\GoogleSearchConsoleSyncService;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('marketing:gsc:sync {--backfill : Re-import Search Console reports}', function (GoogleSearchConsoleSyncService $sync) {
    try {
        $result = $sync->sync((bool) $this->option('backfill'));
        $this->info('Verified Search Console rows: '.$result['recent_rows'].'; history months: '.$result['backfilled_months']);

        return 0;
    } catch (\Throwable) {
        $this->error('Search Console synchronization failed. Review private sync status.');

        return 1;
    }
})->purpose('Sync verified Google Search Console organic queries to private analytics storage');

Schedule::command('marketing:gsc:sync')->dailyAt('04:15')->withoutOverlapping();
Schedule::command('subscriptions:expire-trials')->hourly();

Schedule::command('pharmacy:provisioning:retry --pending-only')->everyFiveMinutes()->withoutOverlapping();

if ((bool) config('backup.schedule_enabled', false)) {
    Schedule::command('pharmacy:backup:create')
        ->dailyAt((string) config('backup.schedule_time', '02:15'))
        ->withoutOverlapping();

    Schedule::command('pharmacy:backup:prune')
        ->dailyAt((string) config('backup.prune_time', '03:15'))
        ->withoutOverlapping();
}
