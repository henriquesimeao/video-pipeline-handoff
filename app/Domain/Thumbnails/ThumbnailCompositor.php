<?php

declare(strict_types=1);

namespace App\Domain\Thumbnails;

use App\Domain\Render\ChannelBrand;
use App\Domain\Render\HyperFramesTemplates;
use App\Domain\Render\RendererClient;
use App\Domain\Render\RendererException;
use App\Domain\Render\RenderErrorMessage;
use App\Domain\Render\SceneCompositionWriter;
use App\Domain\Render\ScenePlanException;
use App\Domain\Scripts\ScriptChecksum;
use App\Enums\AssetType;
use App\Enums\PipelineStepName;
use App\Enums\PipelineStepStatus;
use App\Enums\ThumbnailLayout;
use App\Jobs\Thumbnails\ComposeThumbnail;
use App\Models\Asset;
use App\Models\PipelineStep;
use App\Models\Video;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Composes the three thumbnail options of a video (decision 99), as run by {@see ComposeThumbnail} on queue `render`:
 *
 * 1. one composition folder `thumbnails/<video_id>/<hash>/composition/` (the `thumbnail` template's
 *    `landscape/` + `_shared/` + `media/art.jpg` + the channel logo when any; {@see SceneCompositionWriter}),
 *    content-addressed by the template files, the art and the logo;
 * 2. one `POST /snapshots` per layout (`left`, `bottom`, `center`) at {@see SNAPSHOT_AT} s with the variables `art`,
 *    `text`, `layout` and the channel's colours, heading font and logo ({@see ChannelBrand}). A run does what fits in
 *    {@see RUN_BUDGET_SECONDS} and asks to be released for the rest (the worker timeout is 120 s); finished layouts
 *    are kept between runs in `thumbnails/<video_id>/options/<run>-<variant>-<layout>.<ext>`, where the variant is
 *    the composition hash and the text, so a run that sees a new art starts over;
 * 3. each 1280×720 PNG ≤ 2 000 000 bytes is kept, a bigger one becomes JPEG ({@see ThumbnailImage});
 * 4. in one transaction: the three `option` assets, the video's previous options deleted, the chosen thumbnail
 *    carried over to the new option with the same layout (none chosen stays none), the step `done`. Then the old
 *    files no asset references any more are deleted, and the composition folders of other hashes. Free: nothing
 *    goes to `cost_ledger`.
 *
 * The text: the one passed («Editar texto»), else the step's pending edited text ({@see ThumbnailProduction::pendingText()},
 * consumed once its options are stored), else the text of the current options when it was edited, else
 * `seo.thumbnail.text`, else the title ({@see ThumbnailScript::defaultText()}).
 *
 * The step stays `done` (its art is paid and recorded) while the options are composed; a failure marks it `failed`
 * with the reason, and «Tentar de novo» reuses the art (no new call) and composes again. 503 (every snapshot slot
 * taken) waits for `Retry-After`; another retryable renderer error is retried {@see MAX_RETRYABLE_FAILURES} times.
 */
final readonly class ThumbnailCompositor
{
    public const string TEMPLATE = 'thumbnail';

    public const float SNAPSHOT_AT = 0.5;

    /** HTTP timeout of one snapshot (the service's own limit is 180 s; one snapshot takes a few seconds). */
    public const int SNAPSHOT_TIMEOUT_SECONDS = 50;

    /** After this, a run with layouts left is released (worker timeout 120 s ≥ budget + one snapshot). */
    public const int RUN_BUDGET_SECONDS = 45;

    public const int BUSY_RETRY_SECONDS = 5;

    public const int MAX_RETRY_AFTER_SECONDS = 300;

    /** @var list<int> */
    public const array RETRY_BACKOFF_SECONDS = [10, 30, 60];

    public const int MAX_RETRYABLE_FAILURES = 3;

    public function __construct(
        private RendererClient $client,
        private SceneCompositionWriter $writer,
        private HyperFramesTemplates $templates,
        private ThumbnailAssets $assets,
        private int $maxBytes = ThumbnailImage::MAX_BYTES,
    ) {}

    /**
     * @param  string|null  $text  the edited text («Editar texto»), already validated; null keeps the current one
     * @return int|null seconds before the next run (the job releases itself); null when the run ended (options
     *                  stored, step failed, or nothing to compose)
     */
    public function run(PipelineStep $step, ?string $text, string $runId): ?int
    {
        $step->refresh();
        $video = Video::query()->find($step->video_id);

        if ($video === null || $step->step !== PipelineStepName::Thumbnail) {
            return null;
        }

        if ($step->status !== PipelineStepStatus::Done) {
            // The art is being made again (or failed): its job composes when it is done.
            $this->clean($video, $runId);

            return null;
        }

        $art = $this->assets->usableArt($video);
        if ($art === null) {
            return $this->fail($step, $video, $runId, 'A arte da thumbnail não está no disco: use «Refazer arte».');
        }

        if (! $this->templates->has(self::TEMPLATE)) {
            return $this->fail($step, $video, $runId, ScenePlanException::unknownTemplate(self::TEMPLATE)->getMessage());
        }

        $script = ThumbnailScript::for($video);

        try {
            $brand = ChannelBrand::of($script->channel);
        } catch (ScenePlanException $exception) {
            return $this->fail($step, $video, $runId, $exception->getMessage());
        }

        [$finalText, $source] = $this->text($video, $step, $script, $text);
        $artTarget = 'media/art.'.self::extension($art->path);
        $media = [$artTarget => ['disk' => $art->disk, 'path' => $art->path, 'checksum' => $art->checksum], ...$brand['media']];
        ksort($media, SORT_STRING);

        $hash = ScriptChecksum::forPayload([
            'template' => self::TEMPLATE,
            'template_hash' => $this->templates->folderHash(self::TEMPLATE),
            'media' => (object) array_map(static fn (array $file): string => $file['checksum'], $media),
        ]);
        $compositionDir = ThumbnailAssets::directory($video)."/{$hash}/composition";

        try {
            $this->writer->writeFolder(self::TEMPLATE, $compositionDir, $media, '1', 'thumbnail');
        } catch (ScenePlanException $exception) {
            return $this->fail($step, $video, $runId, $exception->getMessage());
        }

        $variables = [
            'art' => $artTarget,
            'text' => $finalText,
            'color_primary' => $brand['variables']['color_primary'],
            'color_background' => $brand['variables']['color_background'],
            'color_text' => $brand['variables']['color_text'],
            'font_heading' => $brand['variables']['font_heading'],
            ...(isset($brand['variables']['logo']) ? ['logo' => $brand['variables']['logo']] : []),
        ];
        $variant = substr(hash('sha256', $hash."\0".$finalText), 0, 16);
        $started = microtime(true);
        $done = 0;

        foreach (ThumbnailLayout::cases() as $layout) {
            if ($this->optionFile($video, $runId, $variant, $layout) !== null) {
                continue;
            }

            if ($done > 0 && microtime(true) - $started > self::RUN_BUDGET_SECONDS) {
                return 1;
            }

            $delay = $this->snapshot($step, $video, $runId, $variant, $layout, $compositionDir, [...$variables, 'layout' => $layout->value]);
            if ($delay !== false) {
                return $delay;
            }

            $done++;
        }

        // A new art stored while this run composed: start over with it (the variant changes).
        if ($this->assets->usableArt($video)?->getKey() !== $art->getKey()) {
            return 1;
        }

        return $this->finish($step, $video, $runId, $variant, $art, $finalText, $source, $hash);
    }

    /**
     * Ends a run that could not finish (the job failed or gave up): the step `failed` with `$message` when it is still
     * in the composition (`done`), and the run's files removed. Options already stored by this run are kept.
     */
    public function abandon(PipelineStep $step, string $runId, string $message): void
    {
        $video = Video::query()->find($step->video_id);

        if ($video !== null) {
            $this->fail($step, $video, $runId, $message);
        }
    }

    /**
     * @param  array<string, string>  $variables
     * @return int|null|false false when the option was written; else what {@see run()} returns
     */
    private function snapshot(PipelineStep $step, Video $video, string $runId, string $variant, ThumbnailLayout $layout, string $compositionDir, array $variables): int|null|false
    {
        $disk = ThumbnailAssets::disk();
        $snapshotDir = ThumbnailAssets::directory($video)."/runs/{$runId}/{$layout->value}";

        try {
            $paths = $this->client->snapshot($compositionDir, [self::SNAPSHOT_AT], $snapshotDir, $variables, self::SNAPSHOT_TIMEOUT_SECONDS);
        } catch (RendererException $exception) {
            if ($exception->status === 503) {
                return max(1, min(self::MAX_RETRY_AFTER_SECONDS, $exception->retryAfterSeconds ?? self::BUSY_RETRY_SECONDS));
            }

            if ($exception->isRetryable()) {
                $failures = self::addFailure($runId);
                if ($failures <= self::MAX_RETRYABLE_FAILURES) {
                    return self::RETRY_BACKOFF_SECONDS[min($failures, count(self::RETRY_BACKOFF_SECONDS)) - 1];
                }
            }

            return $this->fail($step, $video, $runId, self::rendererFailure($exception));
        }

        $png = isset($paths[0]) && $disk->exists($paths[0]) ? $disk->get($paths[0]) : null;
        if (! is_string($png)) {
            return $this->fail($step, $video, $runId, 'O renderer não devolveu a imagem da thumbnail ('.$layout->label().').');
        }

        try {
            $image = ThumbnailImage::fit($png, $this->maxBytes);
        } catch (InvalidThumbnail $exception) {
            return $this->fail($step, $video, $runId, $exception->getMessage());
        }

        $path = self::optionPath($video, $runId, $variant, $layout).'.'.$image->extension();
        if (! $disk->put($path, $image->bytes)) {
            return $this->fail($step, $video, $runId, 'Não foi possível gravar a thumbnail no disco.');
        }

        $disk->deleteDirectory($snapshotDir);

        return false;
    }

    /**
     * Stores the three options in one transaction (when the step is still `done`), then deletes the old files.
     */
    private function finish(PipelineStep $step, Video $video, string $runId, string $variant, Asset $art, string $text, string $source, string $hash): ?int
    {
        $files = [];
        foreach (ThumbnailLayout::cases() as $layout) {
            $file = $this->optionFile($video, $runId, $variant, $layout);
            if ($file === null) {
                return 1;
            }
            $files[$layout->value] = $file;
        }

        $removed = DB::transaction(function () use ($step, $video, $runId, $art, $text, $source, $hash, $files): ?array {
            $current = PipelineStep::query()->whereKey($step->getKey())->lockForUpdate()->first();
            $locked = Video::query()->whereKey($video->getKey())->lockForUpdate()->first();

            if ($current === null || $locked === null || $current->status !== PipelineStepStatus::Done) {
                return null;
            }

            $previous = $this->assets->options($locked);
            $chosen = null;
            foreach ($previous as $option) {
                if ($option->getKey() === $locked->thumbnail_asset_id) {
                    $chosen = ThumbnailAssets::layoutOf($option);
                }
            }

            $created = [];
            foreach ($files as $layout => $path) {
                $bytes = (string) ThumbnailAssets::disk()->get($path);
                $info = @getimagesizefromstring($bytes);
                $created[$layout] = Asset::query()->create([
                    'video_id' => $locked->getKey(),
                    'pipeline_step_id' => $current->getKey(),
                    'type' => AssetType::Thumbnail,
                    'scene_key' => null,
                    'disk' => ThumbnailAssets::DISK,
                    'path' => $path,
                    'meta' => [
                        'kind' => ThumbnailAssets::KIND_OPTION,
                        'layout' => $layout,
                        'text' => $text,
                        'text_source' => $source,
                        'art_asset_id' => (string) $art->getKey(),
                        'width' => $info === false ? null : $info[0],
                        'height' => $info === false ? null : $info[1],
                        'mime' => $info === false ? null : $info['mime'],
                        'bytes' => strlen($bytes),
                        'run_id' => $runId,
                        'composition_hash' => $hash,
                    ],
                    'checksum' => hash('sha256', $bytes),
                    'input_hash' => null,
                ]);
            }

            $locked->forceFill(['thumbnail_asset_id' => $chosen === null ? null : $created[$chosen->value]->getKey()])->save();

            $removed = [];
            foreach ($previous as $option) {
                $removed[] = ['disk' => $option->disk, 'path' => $option->path];
                $option->delete();
            }

            $current->forceFill(['error' => null, 'finished_at' => now()])->save();

            return $removed;
        });

        if ($removed === null) {
            $this->clean($video, $runId);

            return null;
        }

        if ($source === ThumbnailAssets::TEXT_EDITED) {
            ThumbnailProduction::consumePendingText((string) $step->getKey(), $text);
        }

        $this->assets->deleteUnreferencedFiles($removed);
        $this->clean($video, $runId, keep: array_values($files));
        $this->deleteOldCompositions($video, $hash);

        return null;
    }

    /**
     * Removes the video's composition folders (`thumbnails/<video_id>/<hash>/`) other than `$current` (L4): an older
     * art, logo or template left its own folder.
     */
    private function deleteOldCompositions(Video $video, string $current): void
    {
        $disk = ThumbnailAssets::disk();

        foreach ($disk->directories(ThumbnailAssets::directory($video)) as $directory) {
            $name = basename($directory);

            if ($name !== $current && preg_match('/^[0-9a-f]{64}$/', $name) === 1) {
                $disk->deleteDirectory($directory);
            }
        }
    }

    /**
     * @return null always (what {@see run()} returns for a finished run)
     */
    private function fail(PipelineStep $step, Video $video, string $runId, string $message): null
    {
        PipelineStep::query()
            ->whereKey($step->getKey())
            ->where('status', PipelineStepStatus::Done->value)
            ->update(['status' => PipelineStepStatus::Failed->value, 'error' => $message, 'finished_at' => now()]);

        $this->clean($video, $runId);

        return null;
    }

    /**
     * Removes the run's work files (snapshots, and option files of the run no asset uses, except `$keep`).
     *
     * @param  list<string>  $keep
     */
    private function clean(Video $video, string $runId, array $keep = []): void
    {
        $disk = ThumbnailAssets::disk();
        $directory = ThumbnailAssets::directory($video);
        $disk->deleteDirectory("{$directory}/runs/{$runId}");

        foreach ($disk->files("{$directory}/options") as $file) {
            if (str_starts_with(basename($file), $runId.'-') && ! in_array($file, $keep, true)
                && Asset::query()->where('disk', ThumbnailAssets::DISK)->where('path', $file)->doesntExist()) {
                $disk->delete($file);
            }
        }

        Cache::forget(self::failuresKey($runId));
    }

    /**
     * The text to compose: the one passed («Editar texto»), else the step's pending edited text (an edit whose
     * composition has not finished yet, e.g. it failed and «Tentar de novo» composes again; L1), else the edited text
     * of the current options, else the default.
     *
     * @return array{0: string, 1: string} text and its source
     */
    private function text(Video $video, PipelineStep $step, ThumbnailScript $script, ?string $edited): array
    {
        $edited ??= ThumbnailProduction::pendingText((string) $step->getKey());

        if ($edited !== null) {
            return [$edited, ThumbnailAssets::TEXT_EDITED];
        }

        foreach ($this->assets->options($video) as $option) {
            $current = ThumbnailAssets::textOf($option);

            if ($current !== null && $current['source'] === ThumbnailAssets::TEXT_EDITED) {
                return [$current['text'], ThumbnailAssets::TEXT_EDITED];
            }
        }

        return [$script->defaultText(), $script->defaultTextSource()];
    }

    private function optionFile(Video $video, string $runId, string $variant, ThumbnailLayout $layout): ?string
    {
        $base = self::optionPath($video, $runId, $variant, $layout);

        foreach (['png', 'jpg'] as $extension) {
            if (ThumbnailAssets::disk()->exists("{$base}.{$extension}")) {
                return "{$base}.{$extension}";
            }
        }

        return null;
    }

    private static function optionPath(Video $video, string $runId, string $variant, ThumbnailLayout $layout): string
    {
        return ThumbnailAssets::directory($video)."/options/{$runId}-{$variant}-{$layout->value}";
    }

    private static function extension(string $path): string
    {
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return in_array($extension, ['jpg', 'jpeg', 'png'], true) ? ($extension === 'jpeg' ? 'jpg' : $extension) : 'jpg';
    }

    private static function addFailure(string $runId): int
    {
        $key = self::failuresKey($runId);
        Cache::add($key, 0, 86_400);
        $count = Cache::increment($key);

        return is_int($count) ? $count : 1;
    }

    private static function failuresKey(string $runId): string
    {
        return "thumbnail:compose-failures:{$runId}";
    }

    private static function rendererFailure(RendererException $exception): string
    {
        return RenderErrorMessage::refused('Thumbnail', $exception);
    }
}
