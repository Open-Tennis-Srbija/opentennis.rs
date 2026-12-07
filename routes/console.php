<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


// Every night at midnight Belgrade time: collect matches with Serbian players from external sites
// and email volonteri@opentennis.rs. Each run looks back COLLECTOR_LOOKBACK_DAYS (14), so results
// published late are still picked up; matches already imported are skipped.
// (The four app:update-* commands that used to be scheduled here were deleted in b4704a5.)
Schedule::command('collector:run')
    ->dailyAt('00:00')
    ->timezone('Europe/Belgrade')
    ->withoutOverlapping(180);
