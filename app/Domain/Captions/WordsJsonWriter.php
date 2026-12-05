<?php

declare(strict_types=1);

namespace App\Domain\Captions;

/**
 * `words.json`, the word timings for burned-in captions (decision 54):
 * `{"version":1,"language":"en-US","words":[{"scene_id":"s001","text":"Ever","start_ms":0,"end_ms":180}, …]}`.
 */
final class WordsJsonWriter
{
    public const int VERSION = 1;

    /**
     * @param  list<Word>  $words  absolute times
     */
    public static function write(array $words, string $language): string
    {
        return json_encode([
            'version' => self::VERSION,
            'language' => $language,
            'words' => array_map(static fn (Word $word): array => [
                'scene_id' => $word->sceneId,
                'text' => $word->text,
                'start_ms' => $word->startMs,
                'end_ms' => $word->endMs,
            ], $words),
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
    }
}
