<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Development-only and explicitly opt-in; never schedule production scan clearance.
if (app()->environment('local') && config('haulhub_scanner.scheduled') === true) {
    \Illuminate\Support\Facades\Schedule::command('haulhub:scan-cycle')->everyFiveMinutes()->withoutOverlapping(15);
}
