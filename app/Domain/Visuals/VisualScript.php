<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;

/**
 * The scenes of a video as the image step needs them: its channel (soft-deleted included, for history) and the
 * image prompt of every scene that needs one, in video order.
 *
 * The long video uses every scene of the revision; a Short (`short_key`) uses the `scene_ids` of its entry in the
 * payload's `shorts[]`, in that order.
 */
final readonly class VisualScript
{
    /**
     * @param  list<ImagePrompt>  $prompts
     */
    private function __construct(
        public Video $video,
        public Channel $channel,
        public array $prompts,
    ) {}

    public static function for(Video $video): self
    {
        $revision = ScriptRevision::query()->findOrFail($video->script_revision_id);
        $script = Script::query()->findOrFail($revision->script_id);
        $channel = Channel::withTrashed()->findOrFail($script->channel_id);

        $prompts = [];
        foreach (self::scenes($video, $revision) as $scene) {
            $prompt = ScenePromptBuilder::for($scene, $channel, $video->kind);
            if ($prompt !== null) {
                $prompts[] = $prompt;
            }
        }

        return new self($video, $channel, $prompts);
    }

    public function prompt(string $sceneId): ?ImagePrompt
    {
        foreach ($this->prompts as $prompt) {
            if ($prompt->sceneId === $sceneId) {
                return $prompt;
            }
        }

        return null;
    }

    /**
     * Scene ids with an image, in video order.
     *
     * @return list<string>
     */
    public function sceneIds(): array
    {
        return array_map(static fn (ImagePrompt $prompt): string => $prompt->sceneId, $this->prompts);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private static function scenes(Video $video, ScriptRevision $revision): array
    {
        $payload = $revision->getAttribute('payload');
        $all = is_array($payload) && is_array($payload['scenes'] ?? null) ? array_values(array_filter($payload['scenes'], is_array(...))) : [];

        if ($video->short_key === null) {
            return $all;
        }

        $byId = [];
        foreach ($all as $scene) {
            if (is_string($scene['scene_id'] ?? null)) {
                $byId[$scene['scene_id']] ??= $scene;
            }
        }

        foreach (is_array($payload['shorts'] ?? null) ? $payload['shorts'] : [] as $short) {
            if (is_array($short) && ($short['short_id'] ?? null) === $video->short_key && is_array($short['scene_ids'] ?? null)) {
                $scenes = [];
                foreach ($short['scene_ids'] as $sceneId) {
                    if (is_string($sceneId) && isset($byId[$sceneId])) {
                        $scenes[] = $byId[$sceneId];
                    }
                }

                return $scenes;
            }
        }

        return [];
    }
}
