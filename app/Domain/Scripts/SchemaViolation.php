<?php

declare(strict_types=1);

namespace App\Domain\Scripts;

/**
 * One JSON Schema failure, already translated to pt_BR by {@see JsonSchemaValidator}.
 *
 * `path` holds the JSON Pointer segments of the offending value. For `required` and `additionalProperties`
 * it ends with the missing or extra property name. `conditional` is true when the failing keyword sits inside
 * an `if/then/else` branch.
 */
final readonly class SchemaViolation
{
    /**
     * @param  list<string|int>  $path
     */
    public function __construct(
        public string $keyword,
        public array $path,
        public string $message,
        public bool $conditional = false,
        public mixed $value = null,
    ) {}

    /**
     * JSON Pointer (RFC 6901) of `path`, optionally below `$prefix` segments.
     *
     * @param  list<string|int>  $prefix
     */
    public function pointer(array $prefix = []): string
    {
        return self::pointerFor([...$prefix, ...$this->path]);
    }

    /**
     * @param  list<string|int>  $segments
     */
    public static function pointerFor(array $segments): string
    {
        return implode('', array_map(
            static fn (string|int $segment): string => '/'.str_replace(['~', '/'], ['~0', '~1'], (string) $segment),
            $segments,
        ));
    }
}
