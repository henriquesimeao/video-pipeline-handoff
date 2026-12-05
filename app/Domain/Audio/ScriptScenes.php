<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Channels\ChannelAudioStyle;
use App\Models\ScriptRevision;

/**
 * Scenes of a script revision payload in script order, with the pause rule shared with the captions (T10):
 * before scene i > 0, `pause_section_change_ms` when its `section` differs from scene i−1's, else
 * `pause_between_scenes_ms` (decision 55). A missing or null `section` is normalised to `''` (as the captions do),
 * so a scene without section followed by one with `""` is not a section change.
 *
 * The payload was validated by the importer, so every scene has a `scene_id` and a non-empty `narration`;
 * entries without them are skipped.
 */
final readonly class ScriptScenes
{
    /**
     * @param  list<ScriptScene>  $scenes
     */
    private function __construct(public array $scenes) {}

    public static function fromRevision(ScriptRevision $revision): self
    {
        $payload = $revision->getAttribute('payload');

        return self::fromPayload(is_array($payload) ? $payload : []);
    }

    /**
     * @param  array<array-key, mixed>  $payload
     */
    public static function fromPayload(array $payload): self
    {
        $scenes = [];
        $items = is_array($payload['scenes'] ?? null) ? array_values($payload['scenes']) : [];

        foreach ($items as $item) {
            $sceneId = is_array($item) ? ($item['scene_id'] ?? null) : null;
            $narration = is_array($item) ? ($item['narration'] ?? null) : null;

            if (! is_string($sceneId) || $sceneId === '' || ! is_string($narration) || $narration === '') {
                continue;
            }

            $scenes[] = new ScriptScene(
                index: count($scenes),
                sceneId: $sceneId,
                section: is_string($item['section'] ?? null) ? $item['section'] : '',
                narration: $narration,
                delivery: is_string($item['delivery'] ?? null) && $item['delivery'] !== '' ? $item['delivery'] : null,
            );
        }

        return new self($scenes);
    }

    public function find(string $sceneId): ?ScriptScene
    {
        foreach ($this->scenes as $scene) {
            if ($scene->sceneId === $sceneId) {
                return $scene;
            }
        }

        return null;
    }

    public function at(int $index): ?ScriptScene
    {
        return $this->scenes[$index] ?? null;
    }

    public function previous(ScriptScene $scene): ?ScriptScene
    {
        return $this->at($scene->index - 1);
    }

    public function next(ScriptScene $scene): ?ScriptScene
    {
        return $this->at($scene->index + 1);
    }

    /**
     * Silence before `$scene` in the full narration: 0 for the first scene, then the pause rule.
     */
    public function pauseBeforeMs(ScriptScene $scene, ChannelAudioStyle $style): int
    {
        $previous = $this->previous($scene);

        return match (true) {
            $previous === null => 0,
            $previous->section !== $scene->section => $style->pauseSectionChangeMs,
            default => $style->pauseBetweenScenesMs,
        };
    }

    /**
     * Scene ids in script order.
     *
     * @return list<string>
     */
    public function ids(): array
    {
        return array_map(static fn (ScriptScene $scene): string => $scene->sceneId, $this->scenes);
    }

    public function count(): int
    {
        return count($this->scenes);
    }
}
