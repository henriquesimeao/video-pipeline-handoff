<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use App\Domain\Audio\DeliveryTags;
use App\Domain\Scripts\ScriptChecksum;
use App\Models\Voice;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;

/**
 * One scene's text-to-speech call, built from the channel's voice (decisions 5, 50-53, 56, 63, 64).
 *
 * `text` is what is sent and billed: the audio tag prefix (`tagPrefixLength` characters, 0 when none) followed
 * by the plain `narration`, so `mb_substr($text, $tagPrefixLength) === $narration`. `credits` is what the call
 * will cost (decision 64): ceil(characters of `text` × the model's `credits_per_char`), the same value as
 * {@see TtsResult::$billedCredits} afterwards; use it for estimates and quota checks before calling.
 *
 * Continuity (decision 51): `previous_text` / `next_text` are always sent (neighbour narrations, plain text);
 * with a stitching model the last 3 `previous_request_ids` are sent too (ElevenLabs then ignores `previous_text`).
 * Dropping ids older than 2 hours is the caller's job (decision 63).
 */
final readonly class TtsRequest
{
    public const int MAX_PREVIOUS_REQUEST_IDS = 3;

    /** Voice settings the API accepts; anything else in `voices.settings` is ignored. */
    private const array FLOAT_SETTINGS = ['stability', 'similarity_boost', 'style', 'speed'];

    private const array BOOL_SETTINGS = ['use_speaker_boost'];

    /**
     * @param  array<string, float|bool>  $voiceSettings
     * @param  list<string>  $previousRequestIds
     * @param  list<array{pronunciation_dictionary_id: string, version_id?: string}>  $pronunciationDictionaryLocators
     */
    public function __construct(
        public string $sceneId,
        public string $providerVoiceId,
        public string $modelId,
        public string $text,
        public string $narration,
        public int $tagPrefixLength,
        public ?string $delivery,
        public array $voiceSettings,
        public ?string $previousText,
        public ?string $nextText,
        public array $previousRequestIds,
        public array $pronunciationDictionaryLocators,
        public ?string $languageCode,
        public int $credits,
        public int $sampleRate = TtsResult::SAMPLE_RATE,
    ) {}

    /**
     * Request for one scene with the voice's model (or `$modelId`, used by the model comparison spike).
     *
     * @param  list<string>  $previousRequestIds  request ids of the previous scenes, oldest first
     * @param  int  $sampleRate  PCM rate asked for (`output_format=pcm_<rate>`): 44 100 in production, 24 000 for
     *                           a test video (decision 93); part of {@see inputHash()}
     *
     * @throws ElevenLabsInvalidRequest before any call: the text (tags included) exceeds the model's `max_chars`
     *                                  (`text_too_long`), or `voices.pronunciation_dict` is malformed
     *                                  (`invalid_pronunciation_dictionary`)
     * @throws InvalidArgumentException when the rate is not one of {@see ElevenLabsClient::SAMPLE_RATES}
     */
    public static function forScene(
        Voice $voice,
        string $sceneId,
        string $narration,
        ?string $delivery,
        ?string $previousText,
        ?string $nextText,
        array $previousRequestIds = [],
        ?string $modelId = null,
        int $sampleRate = TtsResult::SAMPLE_RATE,
    ): self {
        ElevenLabsClient::outputFormat($sampleRate);
        $modelId ??= $voice->model_id;
        $model = ModelCapabilities::for($modelId);

        $prefix = DeliveryTags::prefix($delivery, $model->audioTags);
        $text = $prefix.$narration;
        $length = mb_strlen($text);
        if ($length > $model->maxChars) {
            throw ElevenLabsInvalidRequest::withoutStatus('text_too_long', sprintf(
                'scene %s has %d characters; model %s accepts at most %d per request.',
                $sceneId, $length, $modelId, $model->maxChars,
            ));
        }

        $requestIds = $model->stitching
            ? array_slice(array_values(array_filter($previousRequestIds, static fn (string $id): bool => $id !== '')), -self::MAX_PREVIOUS_REQUEST_IDS)
            : [];

        return new self(
            sceneId: $sceneId,
            providerVoiceId: $voice->provider_voice_id,
            modelId: $modelId,
            text: $text,
            narration: $narration,
            tagPrefixLength: mb_strlen($prefix),
            delivery: $delivery,
            voiceSettings: self::knownSettings($voice->settings, $voice->getKey()),
            previousText: self::nonEmpty($previousText),
            nextText: self::nonEmpty($nextText),
            previousRequestIds: $requestIds,
            pronunciationDictionaryLocators: self::locators($voice->pronunciation_dict),
            languageCode: $model->languageCode ? self::primaryLanguage($voice->language) : null,
            credits: $model->creditsFor($length),
            sampleRate: $sampleRate,
        );
    }

    /**
     * `output_format` query value of this request, e.g. `pcm_44100`.
     */
    public function outputFormat(): string
    {
        return ElevenLabsClient::outputFormat($this->sampleRate);
    }

    /**
     * JSON body of `POST /v1/text-to-speech/{voice_id}/with-timestamps`. Empty optional fields are omitted.
     *
     * @return array<string, mixed>
     */
    public function body(): array
    {
        return array_filter([
            'text' => $this->text,
            'model_id' => $this->modelId,
            'voice_settings' => $this->voiceSettings,
            'previous_text' => $this->previousText,
            'next_text' => $this->nextText,
            'previous_request_ids' => $this->previousRequestIds,
            'pronunciation_dictionary_locators' => $this->pronunciationDictionaryLocators,
            'language_code' => $this->languageCode,
        ], static fn (mixed $value): bool => $value !== null && $value !== []);
    }

    /**
     * Characters billed for this request: the whole text sent, tag prefix included.
     */
    public function characterCount(): int
    {
        return mb_strlen($this->text);
    }

    /**
     * Reuse key of the scene's audio (decisions 56, 63 and 93): sha256 of the canonical JSON of scene id, text sent
     * (narration + tag prefix), delivery, provider voice id, model id, voice settings, pronunciation dictionary
     * locators, `language_code` and the output format (`pcm_<rate>`: audio of a 24 kHz test video is never reused
     * by a production video, nor the reverse). Neighbour texts and request ids are not part of it, so changing one
     * scene never invalidates the others.
     */
    public function inputHash(): string
    {
        return ScriptChecksum::forPayload([
            'scene_id' => $this->sceneId,
            'text' => $this->text,
            'delivery' => $this->delivery,
            'voice_id' => $this->providerVoiceId,
            'model_id' => $this->modelId,
            'settings' => (object) $this->voiceSettings,
            'pronunciation_dictionary_locators' => $this->pronunciationDictionaryLocators,
            'language_code' => $this->languageCode,
            'output_format' => 'pcm_'.$this->sampleRate,
        ]);
    }

    /**
     * Known settings only. Numbers may be stored as numeric strings (`"0.5"` → 0.5); a known setting with an
     * unusable value (non-numeric, non-finite, a non-boolean `use_speaker_boost`) is dropped with a log warning.
     *
     * @return array<string, float|bool>
     */
    private static function knownSettings(mixed $settings, mixed $voiceId): array
    {
        if (! is_array($settings)) {
            return [];
        }

        $known = [];
        $dropped = [];

        foreach (self::FLOAT_SETTINGS as $key) {
            if (! array_key_exists($key, $settings) || $settings[$key] === null) {
                continue;
            }

            $value = $settings[$key];
            if ((is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))) && is_finite((float) $value)) {
                $known[$key] = (float) $value;
            } else {
                $dropped[] = $key;
            }
        }

        foreach (self::BOOL_SETTINGS as $key) {
            if (! array_key_exists($key, $settings) || $settings[$key] === null) {
                continue;
            }

            if (is_bool($settings[$key])) {
                $known[$key] = $settings[$key];
            } else {
                $dropped[] = $key;
            }
        }

        if ($dropped !== []) {
            Log::warning('ElevenLabs voice settings with unusable values were not sent.', [
                'voice_id' => $voiceId,
                'settings' => $dropped,
            ]);
        }

        return $known;
    }

    /**
     * `voices.pronunciation_dict` as `"<dictionary_id>"` or `"<dictionary_id>:<version_id>"` → one locator.
     * Blank → none. An empty part or more than one `:` is refused before calling.
     *
     * @return list<array{pronunciation_dictionary_id: string, version_id?: string}>
     *
     * @throws ElevenLabsInvalidRequest
     */
    private static function locators(?string $reference): array
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return [];
        }

        $parts = array_map(trim(...), explode(':', $reference));

        if (count($parts) > 2 || in_array('', $parts, true)) {
            throw ElevenLabsInvalidRequest::withoutStatus(
                'invalid_pronunciation_dictionary',
                'the voice pronunciation dictionary must be "<dictionary_id>" or "<dictionary_id>:<version_id>".',
            );
        }

        return [count($parts) === 1
            ? ['pronunciation_dictionary_id' => $parts[0]]
            : ['pronunciation_dictionary_id' => $parts[0], 'version_id' => $parts[1]]];
    }

    /**
     * BCP 47 → ISO 639-1 primary subtag (`en-US` → `en`); null when the primary subtag is not two letters
     * (`fil-PH`, empty), so `language_code` is omitted.
     */
    private static function primaryLanguage(string $language): ?string
    {
        $primary = strtolower(trim(explode('-', trim($language), 2)[0]));

        return preg_match('/^[a-z]{2}$/', $primary) === 1 ? $primary : null;
    }

    private static function nonEmpty(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : $text;
    }
}
