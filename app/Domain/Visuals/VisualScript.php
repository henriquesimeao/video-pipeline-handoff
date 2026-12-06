<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;

/**
 * The scenes of a video as the image step needs them: its channel (soft-deleted included, for history), the image
 * prompt of every scene that needs one, and the image scenes whose `prompt`/`query` is empty (they get a `failed`
 * step instead of an image), all in video order.
 *
 * The long video uses every scene of the revision; a Short (`short_key`) uses the `scene_ids` of its entry in the
 * payload's `shorts[]`, in that order. A `short_key` missing from `shorts[]` throws {@see VisualScriptException}.
 */
final readonly class VisualScript
{
    /**
     * @param  list<ImagePrompt>  $prompts
     * @param  array<string, string>  $emptyPrompts  scene id → `visual.type`, for image scenes without prompt/query
     * @param  list<string>  $order  every image scene id (with or without prompt), in video order
     */
    private function __construct(
        public Video $video,
        public Channel $channel,
        public array $prompts,
        public array $emptyPrompts,
        private array $order,
    ) {}

    /**
     * @throws VisualScriptException when the video's `short_key` is not in the revision
     */
    public static function for(Video $video): self
    {
        $revision = ScriptRevision::query()->findOrFail($video->script_revision_id);
        $script = Script::query()->findOrFail($revision->script_id);
        $channel = Channel::withTrashed()->findOrFail($script->channel_id);

        $prompts = [];
        $empty = [];
        $order = [];
        $topic = self::topic($revision, $script);
        foreach (self::scenes($video, $revision) as $scene) {
            if (! ScenePromptBuilder::needsImage($scene)) {
                continue;
            }

            /** @var array{scene_id: string, visual: array{type: string}} $scene */
            $sceneId = $scene['scene_id'];
            if (in_array($sceneId, $order, true)) {
                continue;
            }

            $order[] = $sceneId;
            $prompt = ScenePromptBuilder::for($scene, $channel, $video->kind, $topic);
            if ($prompt === null) {
                $empty[$sceneId] = $scene['visual']['type'];
            } else {
                $prompts[] = $prompt;
            }
        }

        return new self($video, $channel, $prompts, $empty, $order);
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
     * Image scene ids (with or without prompt), in video order.
     *
     * @return list<string>
     */
    public function sceneIds(): array
    {
        return $this->order;
    }

    /**
     * pt_BR reason why a scene has no image to generate (empty prompt/query, or not an image scene of this video).
     */
    public function missingPromptReason(string $sceneId): string
    {
        $type = $this->emptyPrompts[$sceneId] ?? null;

        if ($type === null) {
            return sprintf('A cena %s não existe na revisão deste vídeo ou não precisa de imagem.', $sceneId);
        }

        return sprintf(
            'A cena %s (%s) está sem «%s» no roteiro: corrija o roteiro e importe uma nova revisão.',
            $sceneId,
            $type,
            match ($type) {
                'stock' => 'visual.query',
                'template' => 'visual.params.diagram',
                default => 'visual.prompt',
            },
        );
    }

    /**
     * What the video is about, for the diagram prompts (decision 89): the payload's `topic.theme`, else its `title`,
     * else the script's title.
     */
    private static function topic(ScriptRevision $revision, Script $script): string
    {
        $payload = $revision->getAttribute('payload');
        $payload = is_array($payload) ? $payload : [];
        $theme = is_array($payload['topic'] ?? null) ? ($payload['topic']['theme'] ?? null) : null;

        foreach ([$theme, $payload['title'] ?? null, $script->title] as $candidate) {
            if (is_string($candidate) && trim($candidate) !== '') {
                return trim($candidate);
            }
        }

        return '';
    }

    /**
     * @return list<array<array-key, mixed>>
     *
     * @throws VisualScriptException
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

        throw VisualScriptException::unknownShort($video->short_key);
    }
}
