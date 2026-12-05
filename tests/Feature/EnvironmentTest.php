<?php

declare(strict_types=1);

use Illuminate\Support\Facades\DB;

it('runs against the MySQL testing database', function (): void {
    expect(DB::connection()->getDriverName())->toBe('mysql')
        ->and(DB::connection()->getDatabaseName())->toStartWith('video_pipeline_testing')
        ->and(DB::selectOne('select database() as name')->name)->toStartWith('video_pipeline_testing');
});

it('stores and handles dates in UTC', function (): void {
    expect(config('app.timezone'))->toBe('UTC')
        ->and(date_default_timezone_get())->toBe('UTC')
        ->and(config('app.display_timezone'))->toBe('America/Sao_Paulo');
});
