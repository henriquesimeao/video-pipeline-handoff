<?php

declare(strict_types=1);

it('has writable local and public disk roots in the media volume', function (string $directory): void {
    $path = storage_path("app/{$directory}");
    $probe = $path.'/.write-probe-'.bin2hex(random_bytes(6));

    expect(is_dir($path))->toBeTrue()
        ->and(is_writable($path))->toBeTrue()
        ->and(file_put_contents($probe, 'ok'))->toBe(2);

    unlink($probe);
})->with(['private', 'public']);
