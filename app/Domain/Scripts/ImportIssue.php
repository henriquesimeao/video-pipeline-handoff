<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

/**
 * One error or warning found while importing a script.
 *
 * - `code`: stable snake_case English identifier (e.g. `language_mismatch`), safe to test and branch on.
 * - `message`: human message in pt_BR.
 * - `path`: JSON Pointer (RFC 6901) of the offending value, e.g. `/scenes/3/visual/params/year`; `''` is the root,
 *   null when the issue is about the whole document.
 * - `sceneId` / `shortId`: filled whenever the path is inside `scenes[i]` / `shorts[i]`.
 */
final readonly class ImportIssue
{
    public function __construct(
        public string $code,
        public string $message,
        public ?string $path = null,
        public ?string $sceneId = null,
        public ?string $shortId = null,
    ) {}

    /**
     * Shape stored in `script_revisions.warnings`.
     *
     * @return array{code: string, message: string, path: ?string, scene_id: ?string, short_id: ?string}
     */
    public function toArray(): array
    {
        return [
            'code' => $this->code,
            'message' => $this->message,
            'path' => $this->path,
            'scene_id' => $this->sceneId,
            'short_id' => $this->shortId,
        ];
    }
}
