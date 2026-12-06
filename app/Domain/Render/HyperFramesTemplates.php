<?php

declare(strict_types=1);

namespace App\Domain\Render;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * The HyperFrames templates folder as the app and Horizon containers see it (`services.renderer.templates_path`,
 * `./renderer/templates/hyperframes` mounted read-only; contract in its README): one folder per template key with
 * `landscape/index.html` (1920×1080, decision 67), plus `_shared/` used by every template.
 *
 * A scene's composition is the files of `<key>/landscape/` plus `_shared/` (as `_shared/`); {@see folderHash()} is the
 * sha256 of those files (relative paths and contents), so editing a template changes the input hash of its scenes
 * and they are rendered again. Symbolic links, dot files and `_vendor/` (written by the service) are never copied.
 * The hashes are memoised per instance (one request or job).
 */
final class HyperFramesTemplates
{
    public const string SHARED = '_shared';

    public const string ORIENTATION = 'landscape';

    public const string KEY_PATTERN = '/^[a-z0-9_]+$/';

    /** @var array<string, string> */
    private array $hashes = [];

    public function root(): string
    {
        $path = config('services.renderer.templates_path');

        return rtrim(is_string($path) && $path !== '' ? $path : '/srv/renderer/templates/hyperframes', '/');
    }

    /**
     * Whether the key has a HyperFrames implementation (`<key>/landscape/index.html`).
     */
    public function has(string $key): bool
    {
        return preg_match(self::KEY_PATTERN, $key) === 1 && $key !== self::SHARED
            && is_file($this->root().'/'.$key.'/'.self::ORIENTATION.'/index.html');
    }

    /**
     * Files of the key's composition: target path inside the composition folder → absolute source path, sorted.
     *
     * @return array<string, string>
     */
    public function files(string $key): array
    {
        $files = $this->filesUnder($this->root().'/'.$key.'/'.self::ORIENTATION, '');

        foreach ($this->filesUnder($this->root().'/'.self::SHARED, self::SHARED.'/') as $target => $source) {
            $files[$target] = $source;
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    public function folderHash(string $key): string
    {
        if (isset($this->hashes[$key])) {
            return $this->hashes[$key];
        }

        $context = hash_init('sha256');
        foreach ($this->files($key) as $target => $source) {
            hash_update($context, $target."\0".hash_file('sha256', $source)."\n");
        }

        return $this->hashes[$key] = hash_final($context);
    }

    /**
     * @return array<string, string>
     */
    private function filesUnder(string $directory, string $prefix): array
    {
        if (! is_dir($directory)) {
            return [];
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::LEAVES_ONLY,
        );

        $files = [];
        /** @var SplFileInfo $file */
        foreach ($iterator as $file) {
            $relative = substr($file->getPathname(), strlen($directory) + 1);
            $segments = explode('/', $relative);

            if ($file->isLink() || ! $file->isFile() || $segments[0] === '_vendor'
                || array_filter($segments, static fn (string $segment): bool => str_starts_with($segment, '.')) !== []) {
                continue;
            }

            $files[$prefix.$relative] = $file->getPathname();
        }

        return $files;
    }
}
