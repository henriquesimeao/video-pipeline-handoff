<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Jobs\Thumbnails\ComposeThumbnail;
use Closure;
use Illuminate\Bus\UniqueLock;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use WeakReference;

/**
 * A fake `POST /snapshots` of the render service for the thumbnail tests (T15). Never calls the real service.
 *
 * Can be called again in the same test to change the answers: `Http::fake()` keeps the first matching stub, so the
 * stub is registered once per HTTP factory and delegates to the handlers of the latest call.
 */
final class ThumbnailFakes
{
    /** @var WeakReference<object>|null */
    private static ?WeakReference $faked = null;

    /** @var (Closure(Request, array<string, mixed>): mixed)|null */
    private static ?Closure $respond = null;

    /** @var (Closure(array<string, mixed>): string)|null */
    private static ?Closure $png = null;

    /**
     * Default answer: a 1280×720 PNG written at `<output_dir>/at-0.5s.png` on the faked `local` disk.
     *
     * @param  (Closure(Request, array<string, mixed>): mixed)|null  $respond  answers instead when it returns non-null
     *                                                                         (receives the decoded body)
     * @param  (Closure(array<string, mixed>): string)|null  $png  bytes of the PNG written for a body
     */
    public static function snapshots(?Closure $respond = null, ?Closure $png = null): void
    {
        self::$respond = $respond;
        self::$png = $png;

        $factory = Http::getFacadeRoot();
        if (self::$faked?->get() === $factory) {
            return;
        }

        self::$faked = WeakReference::create($factory);

        Http::fake([RenderFakes::URL.'/snapshots' => static function (Request $request): mixed {
            $body = self::body($request);
            $answer = self::$respond === null ? null : (self::$respond)($request, $body);
            if ($answer !== null) {
                return $answer;
            }

            $path = $body['output_dir'].'/at-0.5s.png';
            Storage::disk('local')->put($path, self::$png === null ? VisualFakes::png(1280, 720) : (self::$png)($body));

            return Http::response(['paths' => [$path]]);
        }]);
    }

    /**
     * Decoded bodies of the snapshot requests so far.
     *
     * @return list<array<string, mixed>>
     */
    public static function bodies(): array
    {
        return array_map(self::body(...), RenderFakes::requests('/snapshots'));
    }

    /**
     * @return array<string, mixed>
     */
    public static function body(Request $request): array
    {
        $body = json_decode($request->body(), true);

        return is_array($body) ? $body : [];
    }

    /**
     * As the queue does when a {@see ComposeThumbnail} ends: its unique lock is released.
     */
    public static function composeEnded(string $stepId): void
    {
        (new UniqueLock(app(Repository::class)))->release(new ComposeThumbnail($stepId));
    }
}
