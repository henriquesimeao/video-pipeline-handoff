<?php

declare(strict_types=1);

namespace App\Domain\Captions;

use JsonException;

/**
 * One scene's alignment file written by the audio job (T09 §1, `audio/<input_hash>/<ulid>.alignment.json`):
 *
 * ```json
 * {"version": 1, "scene_id": "s001", "section": "Hook", "narration": "plain narration",
 *  "text_sent": "[curious] plain narration", "tag_prefix_length": 10, "duration_ms": 4210, "request_id": "abc",
 *  "alignment": {"characters": [], "character_start_times_seconds": [], "character_end_times_seconds": []},
 *  "normalized_alignment": null}
 * ```
 *
 * `text_sent` is the narration prefixed by the audio tags (decision 52); `tag_prefix_length` counts the characters
 * of that prefix. Only `version` 1 is accepted. A null `section` (files written before T09b) is read as `''`.
 */
final readonly class SceneAlignmentFile
{
    public const int VERSION = 1;

    public function __construct(
        public string $sceneId,
        public string $section,
        public string $narration,
        public string $textSent,
        public int $tagPrefixLength,
        public int $durationMs,
        public ?string $requestId,
        public ?CharacterAlignment $alignment,
        public ?CharacterAlignment $normalizedAlignment,
    ) {}

    /**
     * @throws InvalidSceneAlignment when the text is not JSON, the version is not 1 or a field has the wrong shape
     */
    public static function fromJson(string $json): self
    {
        try {
            $data = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw InvalidSceneAlignment::notJson($exception->getMessage());
        }

        if (! is_array($data) || array_is_list($data)) {
            throw InvalidSceneAlignment::notJson('the root is not an object');
        }

        if (($data['version'] ?? null) !== self::VERSION) {
            throw InvalidSceneAlignment::unsupportedVersion($data['version'] ?? null);
        }

        $textSent = self::string($data, 'text_sent');
        $tagPrefixLength = self::integer($data, 'tag_prefix_length');

        if ($tagPrefixLength > mb_strlen($textSent)) {
            throw InvalidSceneAlignment::invalidField('tag_prefix_length', 'at most the length of text_sent');
        }

        $requestId = $data['request_id'] ?? null;

        if ($requestId !== null && ! is_string($requestId)) {
            throw InvalidSceneAlignment::invalidField('request_id', 'a string or null');
        }

        $sceneId = self::string($data, 'scene_id');

        if ($sceneId === '') {
            throw InvalidSceneAlignment::invalidField('scene_id', 'a non-empty string');
        }

        return new self(
            sceneId: $sceneId,
            section: self::section($data),
            narration: self::string($data, 'narration'),
            textSent: $textSent,
            tagPrefixLength: $tagPrefixLength,
            durationMs: self::integer($data, 'duration_ms'),
            requestId: $requestId,
            alignment: self::alignment($data, 'alignment'),
            normalizedAlignment: self::alignment($data, 'normalized_alignment'),
        );
    }

    /**
     * Timings used for the words: `alignment` (characters of the text actually sent, so numbers stay as written),
     * else `normalized_alignment`; null when neither has any character (missing or empty lists).
     */
    public function timingSource(): ?CharacterAlignment
    {
        foreach ([$this->alignment, $this->normalizedAlignment] as $source) {
            if ($source !== null && $source->count() > 0) {
                return $source;
            }
        }

        return null;
    }

    /**
     * True when the file has no character timings (none, or only empty lists): the words are spread over
     * `duration_ms` (estimated).
     */
    public function isEstimated(): bool
    {
        return $this->timingSource() === null;
    }

    /**
     * Same file with another section. The section of a reused audio file is the one of the revision that generated
     * it; the captions use the section of the revision being produced, like the narration's pauses.
     */
    public function withSection(string $section): self
    {
        return new self(
            $this->sceneId,
            $section,
            $this->narration,
            $this->textSent,
            $this->tagPrefixLength,
            $this->durationMs,
            $this->requestId,
            $this->alignment,
            $this->normalizedAlignment,
        );
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function string(array $data, string $field): string
    {
        $value = $data[$field] ?? null;

        if (! is_string($value)) {
            throw InvalidSceneAlignment::invalidField($field, 'a string');
        }

        return $value;
    }

    /**
     * `section`, with null (or missing) read as `''`: files written before T09b stored null for a scene without
     * section, while the audio and the captions now both use `''`.
     *
     * @param  array<array-key, mixed>  $data
     */
    private static function section(array $data): string
    {
        return ($data['section'] ?? null) === null ? '' : self::string($data, 'section');
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function integer(array $data, string $field): int
    {
        $value = $data[$field] ?? null;

        if (! is_int($value) || $value < 0) {
            throw InvalidSceneAlignment::invalidField($field, 'an integer ≥ 0');
        }

        return $value;
    }

    /**
     * @param  array<array-key, mixed>  $data
     */
    private static function alignment(array $data, string $field): ?CharacterAlignment
    {
        $value = $data[$field] ?? null;

        return $value === null ? null : CharacterAlignment::fromArray($value, $field);
    }
}
