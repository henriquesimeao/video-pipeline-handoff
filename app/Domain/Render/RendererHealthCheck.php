<?php

declare(strict_types=1);

namespace App\Domain\Render;

use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The render service's `/health`, cached {@see CACHE_SECONDS} (`pipeline.render.health_cache_seconds`), as scalars:
 * whether it can render, what is missing, and the HyperFrames version it runs. The version is part of every scene's
 * input hash (T14f L4): a renderer upgrade renders the scenes again. A failed read is cached too, so the panel and the
 * jobs never hammer a service that is down.
 */
final readonly class RendererHealthCheck
{
    public const string CACHE_KEY = 'renderer:health';

    public const int CACHE_SECONDS = 30;

    public function __construct(private RendererClient $client) {}

    /**
     * @return array{ok: bool, problem: string|null, hyperframes: string|null}
     */
    public function current(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && is_bool($cached['ok'] ?? null) && array_key_exists('hyperframes', $cached)) {
            return [
                'ok' => $cached['ok'],
                'problem' => is_string($cached['problem'] ?? null) ? $cached['problem'] : null,
                'hyperframes' => is_string($cached['hyperframes']) && $cached['hyperframes'] !== '' ? $cached['hyperframes'] : null,
            ];
        }

        try {
            $health = $this->client->health();
            $result = [
                'ok' => $health->ok,
                'problem' => $health->ok ? null : 'ferramenta ausente: '.implode(', ', array_keys(array_filter([
                    'hyperframes' => $health->hyperframes === null,
                    'ffmpeg' => $health->ffmpeg === null,
                    'chromium' => $health->chromium === null,
                ]))),
                'hyperframes' => $health->hyperframes,
            ];
        } catch (Throwable $exception) {
            $result = ['ok' => false, 'problem' => mb_strimwidth($exception->getMessage(), 0, 200, '…'), 'hyperframes' => null];
        }

        $seconds = config('pipeline.render.health_cache_seconds');
        Cache::put(self::CACHE_KEY, $result, is_int($seconds) && $seconds > 0 ? $seconds : self::CACHE_SECONDS);

        return $result;
    }

    /**
     * The HyperFrames version the service runs; null when the service did not answer or has no HyperFrames.
     */
    public function hyperframesVersion(): ?string
    {
        return $this->current()['hyperframes'];
    }
}
