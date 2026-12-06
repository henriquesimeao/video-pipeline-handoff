<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Enums\Renderer as RendererName;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * The render service's `/health`, cached {@see CACHE_SECONDS} (`pipeline.render.health_cache_seconds`), as scalars:
 * whether it answered, what is missing, and the tool versions of the two engines it runs (HyperFrames, and Remotion
 * since T16a). A failed read is cached too, so the panel and the jobs never hammer a service that is down.
 *
 * Availability is per engine (T16c L1): HyperFrames needs `hyperframes`, `ffmpeg` and `chromium`; Remotion needs
 * `remotion`, `remotion_bundle`, `ffmpeg` and `chromium`. The service's `ok` is false as soon as anything is missing,
 * so a broken Remotion never blocks HyperFrames ({@see engineProblem()}).
 *
 * The engine version ({@see engineVersion()}) is part of a scene's input hash (T14f L4, decision 102): an engine
 * upgrade renders the scenes of that engine again. For Remotion it is `<remotion>+<remotion_bundle>` (T16c M2: the
 * compositions live in the bundle, so a rebuilt bundle with the same Remotion version renders again too); shown as
 * {@see versionLabel()} (`4.0.x+<first 12 hex of the bundle>`).
 */
final readonly class RendererHealthCheck
{
    public const string CACHE_KEY = 'renderer:health';

    public const int CACHE_SECONDS = 30;

    /** Fields of `/health` each engine needs. */
    public const array REQUIRED = [
        'hyperframes' => ['hyperframes', 'ffmpeg', 'chromium'],
        'remotion' => ['remotion', 'remotion_bundle', 'ffmpeg', 'chromium'],
    ];

    private const array FIELDS = ['hyperframes', 'ffmpeg', 'chromium', 'remotion', 'remotion_bundle'];

    public function __construct(private RendererClient $client) {}

    /**
     * @return array{ok: bool, reachable: bool, problem: string|null, hyperframes: string|null, ffmpeg: string|null, chromium: string|null, remotion: string|null, remotion_bundle: string|null, clip_fit: string|null, dotlottie: string|null}
     */
    public function current(): array
    {
        $cached = Cache::get(self::CACHE_KEY);

        if (is_array($cached) && is_bool($cached['ok'] ?? null) && is_bool($cached['reachable'] ?? null)
            && array_diff(self::FIELDS, array_keys($cached)) === []) {
            return [
                'ok' => $cached['ok'],
                'reachable' => $cached['reachable'],
                'problem' => is_string($cached['problem'] ?? null) ? $cached['problem'] : null,
                'hyperframes' => self::version($cached['hyperframes']),
                'ffmpeg' => self::version($cached['ffmpeg']),
                'chromium' => self::version($cached['chromium']),
                'remotion' => self::version($cached['remotion']),
                'remotion_bundle' => self::version($cached['remotion_bundle']),
                'clip_fit' => self::version($cached['clip_fit'] ?? null),
                'dotlottie' => self::version($cached['dotlottie'] ?? null),
            ];
        }

        try {
            $health = $this->client->health();
            $versions = [
                'hyperframes' => $health->hyperframes,
                'ffmpeg' => $health->ffmpeg,
                'chromium' => $health->chromium,
                'remotion' => $health->remotion,
                'remotion_bundle' => $health->remotionBundle,
            ];
            $missing = array_keys(array_filter($versions, static fn (?string $version): bool => $version === null));
            $result = [
                'ok' => $health->ok,
                'reachable' => true,
                'problem' => match (true) {
                    $missing !== [] => 'ferramenta ausente: '.implode(', ', $missing),
                    ! $health->ok => 'o renderer respondeu «ok: false» sem dizer o que falta',
                    default => null,
                },
                ...$versions,
                // Not tools: they never make the service «missing» something.
                'clip_fit' => $health->clipFit,
                'dotlottie' => $health->dotlottie,
            ];
        } catch (Throwable $exception) {
            $result = [
                'ok' => false,
                'reachable' => false,
                'problem' => mb_strimwidth($exception->getMessage(), 0, 200, '…'),
                ...array_fill_keys([...self::FIELDS, 'clip_fit', 'dotlottie'], null),
            ];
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

    /**
     * How the service fits a character clip to its scene (`/health` `clip_fit`, T18g): part of the input hash of a
     * `character_clip` scene, so a change of the fit renders those scenes again. Null when the service did not answer
     * or is an image without it; planning clip scenes is blocked then, like a missing engine version.
     */
    public function clipFit(): ?string
    {
        return $this->current()['clip_fit'];
    }

    /**
     * The version of the dotLottie player the service writes into `lottie` compositions (`/health` `dotlottie`, T22b,
     * decision 107): part of the input hash of a `lottie` scene, so a player upgrade renders those scenes again. Null
     * when the service did not answer or is an image without it; planning `lottie` scenes is blocked then.
     */
    public function dotlottie(): ?string
    {
        return $this->current()['dotlottie'];
    }

    /**
     * The version of the engine that enters the scene hash: the HyperFrames version, or `<remotion>+<remotion_bundle>`
     * for Remotion; null when the service did not answer or lacks it (for Remotion: the version or the bundle).
     */
    public function engineVersion(RendererName $engine): ?string
    {
        $health = $this->current();

        return match ($engine) {
            RendererName::HyperFrames => $health['hyperframes'],
            RendererName::Remotion => $health['remotion'] === null || $health['remotion_bundle'] === null
                ? null
                : $health['remotion'].'+'.$health['remotion_bundle'],
        };
    }

    /**
     * Why the engine cannot render now (pt_BR), or null when it can (T16c L1). Only the engine's own fields count:
     * HyperFrames keeps working when the Remotion bundle is missing, and the other way round. When the service did
     * not answer, or answered `ok: false` with nothing missing, its problem text is shown.
     */
    public function engineProblem(RendererName $engine): ?string
    {
        $health = $this->current();
        $unavailable = static fn (string $reason): string => sprintf('O renderer não está disponível (%s): suba o serviço com «docker compose up -d renderer».', $reason);

        if (! $health['reachable']) {
            return $unavailable($health['problem'] ?? 'sem resposta');
        }

        $required = self::REQUIRED[$engine->value];
        $shared = array_values(array_filter(
            $required,
            static fn (string $field): bool => ! in_array($field, ['remotion', 'remotion_bundle'], true) && $health[$field] === null,
        ));

        if ($shared !== []) {
            return $unavailable('ferramenta ausente: '.implode(', ', $shared));
        }

        if ($engine === RendererName::Remotion && $health['remotion'] === null) {
            return 'O renderer não tem o Remotion (imagem anterior à T16a?): reconstrua e suba o serviço com «docker compose up -d --build renderer».';
        }

        if ($engine === RendererName::Remotion && $health['remotion_bundle'] === null) {
            return 'O renderer não tem o bundle do Remotion (remotion_bundle ausente no /health): reconstrua e suba o serviço com «docker compose up -d --build renderer».';
        }

        $anyMissing = array_filter(self::FIELDS, static fn (string $field): bool => $health[$field] === null) !== [];
        if (! $health['ok'] && ! $anyMissing) {
            return $unavailable($health['problem'] ?? 'o renderer respondeu «ok: false»');
        }

        return null;
    }

    /**
     * The engine version as shown and stored in a final's `engine_version` (T16c M2): HyperFrames as it is, Remotion
     * as `<remotion>+<first 12 hex of the bundle>`.
     */
    public static function versionLabel(RendererName $engine, ?string $version): ?string
    {
        if ($version === null || $version === '') {
            return null;
        }

        if ($engine !== RendererName::Remotion) {
            return $version;
        }

        $plus = strrpos($version, '+');

        return $plus === false ? $version : substr($version, 0, $plus).'+'.substr($version, $plus + 1, 12);
    }

    private static function version(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }
}
