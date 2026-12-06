<?php

declare(strict_types=1);

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Staging folders of clip uploads left behind (decision 104, T18f L6): files older than one day.
Schedule::command('pipeline:clips-staging-clean')->daily()->withoutOverlapping();
