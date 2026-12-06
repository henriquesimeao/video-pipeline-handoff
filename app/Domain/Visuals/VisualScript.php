<?php

declare(strict_types=1);

namespace App\Domain\Visuals;

use App\Models\Channel;
use App\Models\Character;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;

/**
 * The scenes of a video as the image step needs them: its channel (soft-deleted included, for history), the image
 * prompt of every scene that needs one, the image scenes whose `prompt`/`query` is empty (they get a `failed` step
 * instead of an image), and the character scenes when the channel has a ready `reference` character (decision 104,
 * {@see CharacterPromptBuilder}), all in video order.
 *
 * The long video uses every scene of the revision; a Short (`short_key`) uses the `scene_ids` of its entry in the
 * payload's `shorts[]`, in that order. A `short_key` missing from `shorts[]` throws {@see VisualScriptException}.
 */
final readonly class VisualScript
{
    /**
     * @param  list<ImagePrompt>  $prompts
     * @param  array<string, string>  $emptyPrompts  scene id → `visual.type`, for image scenes without prompt/query
     * @param  list<string>  $order  every image and character scene id (with or without prompt), in video order
     * @param  list<CharacterScene>  $characterScenes
     * @param  list<string>  $payloadCharacterSceneIds  every `character` scene of the script (decision 104), whether or
     *                                                  not the channel's character is ready now (T18f M1)
     */
    private function __construct(
        public Video $video,
        public Channel $channel,
        public array $prompts,
        public array $emptyPrompts,
        private array $order,
        public array $characterScenes = [],
        public ?Character $character = null,
        private array $payloadCharacterSceneIds = [],
    ) {}

    /**
     * @throws VisualScriptException when the video's `short_key` is not in the revision
     */
    public static function for(Video $video): self
    {
        $revision = ScriptRevision::query()->findOrFail($video->script_revision_id);
        $script = Script::query()->findOrFail($revision->script_id);
        $channel = Channel::withTrashed()->findOrFail($script->channel_id);
        $character = CharacterPromptBuilder::readyCharacter($channel);

        $prompts = [];
        $empty = [];
        $order = [];
        $characters = [];
        $payloadCharacterIds = [];
        $topic = self::topic($revision, $script);
        foreach (self::scenes($video, $revision) as $index => $scene) {
            if (CharacterPromptBuilder::isCharacterScene($scene) && ! in_array((string) $scene['scene_id'], $payloadCharacterIds, true)) {
                $payloadCharacterIds[] = (string) $scene['scene_id'];
            }

            if ($character !== null && CharacterPromptBuilder::isCharacterScene($scene)) {
                /** @var string $sceneId */
                $sceneId = $scene['scene_id'];
                if (! in_array($sceneId, $order, true)) {
                    $order[] = $sceneId;
                    $characters[] = CharacterPromptBuilder::for($scene, $index, $character, $channel, $video->kind);
                }

                continue;
            }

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

        return new self($video, $channel, $prompts, $empty, $order, $characters, $character, $payloadCharacterIds);
    }

    /**
     * Ids of every `character` scene of the script, in video order, read from the payload alone. Unlike
     * {@see characterSceneIds()}, it does not depend on the channel's character being ready now: a step of such a
     * scene created at «Produzir» stays a character step (it waits for the audio, and resolves to the narrator card
     * when the character is no longer available), never a plain image step.
     *
     * @return list<string>
     */
    public function payloadCharacterSceneIds(): array
    {
        return $this->payloadCharacterSceneIds;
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
     * The character scene with that id (decision 104), or null.
     */
    public function characterScene(string $sceneId): ?CharacterScene
    {
        foreach ($this->characterScenes as $scene) {
            if ($scene->sceneId === $sceneId) {
                return $scene;
            }
        }

        return null;
    }

    /**
     * Ids of the character scenes, in video order.
     *
     * @return list<string>
     */
    public function characterSceneIds(): array
    {
        return array_map(static fn (CharacterScene $scene): string => $scene->sceneId, $this->characterScenes);
    }

    /**
     * Image scene ids (with or without prompt) and character scene ids, in video order.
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
