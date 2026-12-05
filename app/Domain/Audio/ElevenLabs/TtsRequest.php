<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

use App\Domain\Audio\DeliveryTags;
use App\Domain\Scripts\ScriptChecksum;
use App\Models\Voice;

/**
 * One scene's text-to-speech call, built from the channel's voice (decisions 5, 50-53, 56).
 *
 * Continuity (decision 51): `previous_text` / `next_text` are always sent (neighbour narrations, plain text);
 * with a stitching model the last 3 `previous_request_ids` are sent too (ElevenLabs then ignores `previous_text`).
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
        public ?string $delivery,
        public array $voiceSettings,
        public ?string $previousText,
        public ?string $nextText,
        public array $previousRequestIds,
        public array $pronunciationDictionaryLocators,
        public ?string $languageCode,
    ) {}

    /**
     * Request for one scene with the voice's model (or `$modelId`, used by the model comparison spike).
     *
     * @param  list<string>  $previousRequestIds  request ids of the previous scenes, oldest first
     *
     * @throws ElevenLabsInvalidRequest when the text (tags included) exceeds the model's `max_chars`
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
    ): self {
        $modelId ??= $voice->model_id;
        $model = ModelCapabilities::for($modelId);

        $text = DeliveryTags::apply($narration, $delivery, $model->audioTags);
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
            delivery: $delivery,
            voiceSettings: self::knownSettings($voice->settings),
            previousText: self::nonEmpty($previousText),
            nextText: self::nonEmpty($nextText),
            previousRequestIds: $requestIds,
            pronunciationDictionaryLocators: self::locators($voice->pronunciation_dict),
            languageCode: $model->languageCode ? self::primaryLanguage($voice->language) : null,
        );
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
     * Reuse key of the scene's audio (decision 56): sha256 of the canonical JSON of scene id, narration, delivery,
     * provider voice id, model id and voice settings. Neighbour texts and request ids are not part of it, so
     * changing one scene never invalidates the others.
     */
    public function inputHash(): string
    {
        return ScriptChecksum::forPayload([
            'scene_id' => $this->sceneId,
            'narration' => $this->narration,
            'delivery' => $this->delivery,
            'voice_id' => $this->providerVoiceId,
            'model_id' => $this->modelId,
            'settings' => (object) $this->voiceSettings,
        ]);
    }

    /**
     * @return array<string, float|bool>
     */
    private static function knownSettings(mixed $settings): array
    {
        if (! is_array($settings)) {
            return [];
        }

        $known = [];
        foreach (self::FLOAT_SETTINGS as $key) {
            if (is_int($settings[$key] ?? null) || is_float($settings[$key] ?? null)) {
                $known[$key] = (float) $settings[$key];
            }
        }
        foreach (self::BOOL_SETTINGS as $key) {
            if (is_bool($settings[$key] ?? null)) {
                $known[$key] = $settings[$key];
            }
        }

        return $known;
    }

    /**
     * `voices.pronunciation_dict` as `"<dictionary_id>"` or `"<dictionary_id>:<version_id>"` → one locator.
     *
     * @return list<array{pronunciation_dictionary_id: string, version_id?: string}>
     */
    private static function locators(?string $reference): array
    {
        $reference = trim((string) $reference);
        if ($reference === '') {
            return [];
        }

        [$dictionaryId, $versionId] = array_pad(explode(':', $reference, 2), 2, '');
        $dictionaryId = trim($dictionaryId);
        $versionId = trim($versionId);

        if ($dictionaryId === '') {
            return [];
        }

        return [$versionId === ''
            ? ['pronunciation_dictionary_id' => $dictionaryId]
            : ['pronunciation_dictionary_id' => $dictionaryId, 'version_id' => $versionId]];
    }

    /**
     * BCP 47 → primary language subtag (`en-US` → `en`).
     */
    private static function primaryLanguage(string $language): ?string
    {
        $primary = strtolower(trim(explode('-', $language, 2)[0]));

        return $primary === '' ? null : $primary;
    }

    private static function nonEmpty(?string $text): ?string
    {
        return $text === null || trim($text) === '' ? null : $text;
    }
}
