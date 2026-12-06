<?php

declare(strict_types=1);

namespace App\Domain\Render;

use App\Domain\Audio\ScriptScene;
use App\Enums\Renderer as RendererName;
use App\Models\Animation;
use App\Models\Channel;
use App\Models\Video;

/**
 * What {@see ScenePlanner} computes once per plan of a video (T14f M3): the scenes in script order, the timing of the
 * whole video, the payload scenes by id, the channel's brand (colours, fonts, logo with its checksum), the engine and
 * its version, the render settings that enter the hash and the template-folder hashes (memoised here). Building one
 * scene from it reads only that scene's image, so planning one scene of a long video costs the same as planning one of
 * a short video.
 *
 * For Remotion the templates are bundled in the renderer image (T16a), so the engine version stands for the
 * template-folder hash ({@see folderHash()}).
 *
 * @internal
 */
final class ScenePlanContext
{
    /** @var array<string, string> template key → folder hash */
    private array $folderHashes = [];

    /** @var array<string, Animation|null> animation key → the animation that resolves for the channel */
    private array $animations = [];

    /**
     * @param  list<ScriptScene>  $scenes
     * @param  list<SceneTiming>  $timeline  same order as `$scenes`
     * @param  array<string, array<array-key, mixed>>  $raw  payload scenes by id
     * @param  array{variables: array<string, string>, media: array<string, array{disk: string, path: string, checksum: string}>}  $brand
     * @param  array<string, string>  $renderSettings  engine settings and version (in the input hash)
     */
    public function __construct(
        public readonly Video $video,
        public readonly Channel $channel,
        public readonly array $scenes,
        public readonly array $timeline,
        public readonly array $raw,
        public readonly array $brand,
        public readonly int $fps,
        public readonly array $renderSettings,
        private readonly HyperFramesTemplates $templates,
        public readonly RendererName $engine = RendererName::HyperFrames,
        public readonly string $engineVersion = '',
    ) {}

    public function folderHash(string $template): string
    {
        if ($this->engine === RendererName::Remotion) {
            return $this->engineVersion;
        }

        return $this->folderHashes[$template] ??= $this->templates->folderHash($template);
    }

    /**
     * The library animation with that key for the video's channel (its own, else a global one), looked up once per
     * plan; null when there is none.
     */
    public function animation(string $key): ?Animation
    {
        if (! array_key_exists($key, $this->animations)) {
            $this->animations[$key] = Animation::resolveFor($this->channel, $key);
        }

        return $this->animations[$key];
    }
}
