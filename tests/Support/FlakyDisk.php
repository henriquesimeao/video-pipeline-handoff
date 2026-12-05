<?php

declare(strict_types=1);

namespace Tests\Support;

use Closure;
use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use LogicException;

/**
 * A fake disk whose `put()` goes through a callback, to simulate write failures (the `local` disk returns false
 * instead of throwing), truncated files, or something happening while a file is written.
 */
final class FlakyDisk extends FilesystemAdapter
{
    /**
     * @var Closure(string, string, Closure(string): bool): bool
     */
    private Closure $onPut;

    /**
     * Wraps the (already faked) disk `$name`, keeping its files. `$onPut` receives the path, the contents and a
     * writer that stores the given contents; it returns what `put()` returns.
     *
     * @param  Closure(string, string, Closure(string): bool): bool  $onPut
     */
    public static function wrap(string $name, Closure $onPut): self
    {
        $current = Storage::disk($name);

        if (! $current instanceof FilesystemAdapter) {
            throw new LogicException("Disk {$name} is not a FilesystemAdapter.");
        }

        $disk = new self($current->getDriver(), $current->getAdapter(), $current->getConfig());
        $disk->onPut = $onPut;
        Storage::set($name, $disk);

        return $disk;
    }

    /**
     * @param  string  $path
     * @param  mixed  $contents
     * @param  mixed  $options
     */
    public function put($path, $contents, $options = []): string|bool
    {
        if (! is_string($contents)) {
            return parent::put($path, $contents, $options);
        }

        return ($this->onPut)($path, $contents, fn (string $stored): bool => (bool) parent::put($path, $stored, $options));
    }
}
