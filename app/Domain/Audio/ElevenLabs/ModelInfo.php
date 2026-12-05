<?php

declare(strict_types=1);

namespace App\Domain\Audio\ElevenLabs;

/**
 * One entry of `GET /v1/models`.
 */
final readonly class ModelInfo
{
    /**
     * @param  list<string>  $languages  language ids (e.g. `en`, `pt`)
     */
    public function __construct(
        public string $modelId,
        public ?string $name,
        public bool $canDoTextToSpeech,
        public ?int $maximumTextLengthPerRequest,
        public array $languages,
    ) {}

    /**
     * Null when the entry has no `model_id`. `languages` accepts objects (`{language_id, name}`) or plain strings.
     */
    public static function fromApi(mixed $data): ?self
    {
        if (! is_array($data) || ! is_string($data['model_id'] ?? null) || $data['model_id'] === '') {
            return null;
        }

        $languages = [];
        foreach (is_array($data['languages'] ?? null) ? $data['languages'] : [] as $language) {
            $id = is_array($language) ? ($language['language_id'] ?? null) : $language;
            if (is_string($id) && $id !== '') {
                $languages[] = $id;
            }
        }

        $maxLength = $data['maximum_text_length_per_request'] ?? null;

        return new self(
            modelId: $data['model_id'],
            name: is_string($data['name'] ?? null) ? $data['name'] : null,
            canDoTextToSpeech: ($data['can_do_text_to_speech'] ?? false) === true,
            maximumTextLengthPerRequest: is_int($maxLength) ? $maxLength : null,
            languages: $languages,
        );
    }
}
