<?php

declare(strict_types=1);

namespace App\Domain\Audio;

use App\Domain\Audio\ElevenLabs\ElevenLabsInvalidRequest;
use App\Domain\Audio\ElevenLabs\ModelCapabilities;
use App\Domain\Audio\ElevenLabs\TtsRequest;
use App\Domain\Audio\ElevenLabs\TtsResult;
use App\Domain\Channels\ChannelAudioStyle;
use App\Models\Channel;
use App\Models\Script;
use App\Models\ScriptRevision;
use App\Models\Video;
use App\Models\Voice;

/**
 * What the audio of a script revision needs: its channel (soft-deleted included, for history), the channel's voice
 * (null when it is soft-deleted: the voice belongs to the channel and a deleted one is never used), its scenes and
 * the PCM rate of the requests (44 100 in production, 24 000 for a test video; decision 93).
 */
final readonly class AudioScript
{
    private function __construct(
        public ScriptRevision $revision,
        public Script $script,
        public Channel $channel,
        public ?Voice $voice,
        public ScriptScenes $scenes,
        public int $sampleRate,
    ) {}

    public static function for(ScriptRevision $revision, int $sampleRate = TtsResult::SAMPLE_RATE): self
    {
        $script = Script::query()->findOrFail($revision->script_id);
        $channel = Channel::withTrashed()->findOrFail($script->channel_id);

        return new self($revision, $script, $channel, $channel->voice, ScriptScenes::fromRevision($revision), $sampleRate);
    }

    /**
     * The script of a video, at the video's PCM rate ({@see Video::audioSampleRate()}).
     */
    public static function forVideo(Video $video): self
    {
        return self::for(ScriptRevision::query()->findOrFail($video->script_revision_id), $video->audioSampleRate());
    }

    public function style(): ChannelAudioStyle
    {
        return $this->channel->audioStyle();
    }

    /**
     * Capabilities of the voice's model; null without a voice.
     */
    public function model(): ?ModelCapabilities
    {
        return $this->voice === null ? null : ModelCapabilities::for($this->voice->model_id);
    }

    /**
     * Scenes run one after the other (a chain) when the model supports request stitching (decision 51).
     */
    public function stitching(): bool
    {
        return $this->model()->stitching ?? false;
    }

    /**
     * The scene's TTS request with the neighbour narrations as `previous_text` / `next_text`.
     *
     * @param  list<string>  $previousRequestIds  oldest first, already filtered to the last 2 hours
     *
     * @throws ElevenLabsInvalidRequest when the text is too long for the model or the voice's dictionary is malformed
     */
    public function request(ScriptScene $scene, array $previousRequestIds = []): TtsRequest
    {
        if ($this->voice === null) {
            throw ElevenLabsInvalidRequest::withoutStatus('voice_unavailable', 'the channel voice was deleted.');
        }

        return TtsRequest::forScene(
            $this->voice,
            $scene->sceneId,
            $scene->narration,
            $scene->delivery,
            $this->scenes->previous($scene)?->narration,
            $this->scenes->next($scene)?->narration,
            $previousRequestIds,
            sampleRate: $this->sampleRate,
        );
    }

    /**
     * Credits the scene will cost (decision 64), also when the text is too long to be sent; 0 without a voice.
     */
    public function credits(ScriptScene $scene): int
    {
        $model = $this->model();
        if ($model === null) {
            return 0;
        }

        try {
            return $this->request($scene)->credits;
        } catch (ElevenLabsInvalidRequest) {
            return $model->creditsFor(mb_strlen(DeliveryTags::apply($scene->narration, $scene->delivery, $model->audioTags)));
        }
    }
}
