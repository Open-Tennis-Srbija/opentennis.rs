<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');


// Collect matches with Serbian players from external sites and email volonteri@opentennis.rs.
// (The four app:update-* commands that used to be scheduled here were deleted in b4704a5.)
Schedule::command('collector:run')
    ->dailyAt('07:00')
    ->timezone('Europe/Belgrade')
    ->withoutOverlapping(180);
