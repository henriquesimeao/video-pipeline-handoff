<?php

declare(strict_types=1);

namespace App\Filament\Resources\Scripts\Support;

use App\Domain\Scripts\NarrationDuration;
use Illuminate\Support\HtmlString;
use Illuminate\Support\Str;

/**
 * Read-only figures of a script revision payload for the panel: scenes, totals, shorts and sources.
 * Durations are estimates at {@see NarrationDuration::WORDS_PER_MINUTE} words per minute; the real ones
 * come from the audio (Phase 2).
 *
 * @phpstan-type SceneRow array{scene_id: string, section: ?string, narration: string, words: int, estimated: string, visual: string, pose: ?string, emotion: ?string}
 * @phpstan-type ShortRow array{short_id: string, title: string, scene_ids: list<string>, words: int, estimated: string}
 * @phpstan-type SourceRow array{source_id: string, title: string, url: ?string, accessed_on: ?string}
 * @phpstan-type Totals array{scenes: int, words: int, estimated: string, target: ?string}
 */
final readonly class RevisionSummary
{
    public const int EXCERPT_LENGTH = 80;

    /**
     * @param  array<array-key, mixed>  $payload  the revision payload (decoded JSON)
     * @param  bool  $channelHasCharacter  false when the script's channel has no character (or it was soft-deleted):
     *                                     `character` objects are then ignored, as the importer does, so no pose is shown
     * @param  array<string, string>  $expressions  description by code of a `reference` character's expressions and
     *                                              gestures (decision 100): pose and emotion codes are shown with them
     */
    public function __construct(
        private array $payload,
        private bool $channelHasCharacter = true,
        private array $expressions = [],
    ) {}

    /**
     * @return list<SceneRow>
     */
    public function scenes(): array
    {
        $rows = [];

        foreach ($this->items('scenes') as $scene) {
            $words = NarrationDuration::words(self::string($scene, 'narration') ?? '');
            $visualType = self::string($scene, 'visual.type') ?? '—';
            $template = self::string($scene, 'visual.template');

            $rows[] = [
                'scene_id' => self::string($scene, 'scene_id') ?? '—',
                'section' => self::string($scene, 'section'),
                'narration' => self::string($scene, 'narration') ?? '',
                'words' => $words,
                'estimated' => NarrationDuration::format(NarrationDuration::estimatedSeconds($words)),
                'visual' => $visualType === 'template' && $template !== null ? "template · {$template}" : $visualType,
                'pose' => $this->channelHasCharacter ? $this->expression(self::string($scene, 'character.pose')) : null,
                'emotion' => $this->channelHasCharacter ? $this->expression(self::string($scene, 'character.emotion')) : null,
            ];
        }

        return $rows;
    }

    /**
     * A pose or emotion as written, or "E1 — description" when it is a known expression code (case-insensitive).
     */
    private function expression(?string $value): ?string
    {
        if ($value === null || $this->expressions === []) {
            return $value;
        }

        foreach ($this->expressions as $code => $description) {
            if (mb_strtoupper($value) === mb_strtoupper($code)) {
                return $description === '' ? $code : "{$code} — {$description}";
            }
        }

        return $value;
    }

    /**
     * @return Totals
     */
    public function totals(): array
    {
        $words = array_sum(array_column($this->scenes(), 'words'));
        $target = data_get($this->payload, 'target_duration_sec');

        return [
            'scenes' => count($this->items('scenes')),
            'words' => $words,
            'estimated' => NarrationDuration::format(NarrationDuration::estimatedSeconds($words)),
            'target' => is_int($target) ? NarrationDuration::format($target) : null,
        ];
    }

    /**
     * Estimated duration of a short: narration of its scenes plus its `hook` (an extra line recorded only for the short).
     *
     * @return list<ShortRow>
     */
    public function shorts(): array
    {
        $wordsByScene = array_column($this->scenes(), 'words', 'scene_id');
        $rows = [];

        foreach ($this->items('shorts') as $short) {
            $sceneIds = array_values(array_filter((array) ($short['scene_ids'] ?? []), is_string(...)));
            $words = NarrationDuration::words(self::string($short, 'hook') ?? '');

            foreach ($sceneIds as $sceneId) {
                $words += $wordsByScene[$sceneId] ?? 0;
            }

            $rows[] = [
                'short_id' => self::string($short, 'short_id') ?? '—',
                'title' => self::string($short, 'title') ?? '',
                'scene_ids' => $sceneIds,
                'words' => $words,
                'estimated' => NarrationDuration::format(NarrationDuration::estimatedSeconds($words)),
            ];
        }

        return $rows;
    }

    /**
     * @return list<SourceRow>
     */
    public function sources(): array
    {
        $rows = [];

        foreach ($this->items('sources') as $source) {
            $url = self::string($source, 'url');

            $rows[] = [
                'source_id' => self::string($source, 'source_id') ?? '—',
                'title' => self::string($source, 'title') ?? '',
                // Only web links become clickable (the contract already requires http/https).
                'url' => $url !== null && preg_match('#^https?://#i', $url) === 1 ? $url : null,
                'accessed_on' => self::string($source, 'accessed_on'),
            ];
        }

        return $rows;
    }

    /**
     * The first {@see EXCERPT_LENGTH} characters of a narration; a longer text expands to the full text on click.
     */
    public static function narrationExcerpt(string $narration): string|HtmlString
    {
        if (mb_strlen($narration) <= self::EXCERPT_LENGTH) {
            return $narration;
        }

        return new HtmlString(sprintf(
            '<details><summary style="cursor: pointer">%s</summary><div style="margin-top: 0.25rem; white-space: pre-line">%s</div></details>',
            e(Str::limit($narration, self::EXCERPT_LENGTH, '…')),
            e($narration),
        ));
    }

    /**
     * Link to a source, opened in a new tab without giving the target page access to the panel.
     */
    public static function sourceLink(string $title, ?string $url): string|HtmlString
    {
        if ($url === null) {
            return $title;
        }

        return new HtmlString(sprintf(
            '<a href="%s" target="_blank" rel="noopener noreferrer" style="text-decoration: underline">%s</a>',
            e($url),
            e($title !== '' ? $title : $url),
        ));
    }

    /**
     * Objects of a top-level list of the payload.
     *
     * @return list<array<array-key, mixed>>
     */
    private function items(string $list): array
    {
        $items = $this->payload[$list] ?? [];

        return is_array($items) ? array_values(array_filter($items, is_array(...))) : [];
    }

    /**
     * @param  array<array-key, mixed>  $item
     */
    private static function string(array $item, string $key): ?string
    {
        $value = data_get($item, $key);

        return is_string($value) && $value !== '' ? $value : null;
    }
}
