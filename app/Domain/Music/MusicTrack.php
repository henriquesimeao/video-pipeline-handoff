<?php

declare(strict_types=1);

namespace App\Domain\Music;

use App\Domain\Scripts\ScriptChecksum;
use App\Models\Channel;
use App\Models\ScriptRevision;
use App\Models\Video;

/**
 * The background track a video asks for: the prompt built from the revision's `music` and the channel style, with
 * the configured model, length and format, the credits it consumes and its input hash.
 *
 * The input hash (sha256 of the canonical JSON of prompt, model, length and format) identifies the track for reuse
 * (decision 56 style): the same hash in another video of the same channel means the same file can be used again.
 */
final readonly class MusicTrack
{
    private function __construct(
        public Channel $channel,
        public string $prompt,
        public MusicSettings $settings,
    ) {}

    /**
     * Null when the revision payload has no `music` object (the script asks for no track).
     */
    public static function for(Video $video, ?MusicSettings $settings = null): ?self
    {
        $payload = ScriptRevision::query()->whereKey($video->script_revision_id)->value('payload');
        $payload = is_array($payload) ? $payload : [];
        $music = $payload['music'] ?? null;

        if (! is_array($music)) {
            return null;
        }

        $channel = $video->resolveChannel();

        return new self($channel, MusicPromptBuilder::for($music, $channel), $settings ?? MusicSettings::fromConfig());
    }

    public function credits(): int
    {
        return $this->settings->credits();
    }

    public function inputHash(): string
    {
        return ScriptChecksum::forPayload([
            'prompt' => $this->prompt,
            'model_id' => $this->settings->modelId,
            'length_ms' => $this->settings->lengthMs,
            'output_format' => $this->settings->outputFormat,
        ]);
    }
}
