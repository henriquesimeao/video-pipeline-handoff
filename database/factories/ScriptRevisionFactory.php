<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Domain\Scripts\ScriptChecksum;
use App\Enums\ScriptFormat;
use App\Models\Script;
use App\Models\ScriptRevision;
use Illuminate\Database\Eloquent\Factories\Factory;
use RuntimeException;

/**
 * Default payload: the contract example (`docs/contracts/examples/elevator.v1.json`), made consistent with the
 * revision's script (channel_id, title, format, revision; `script_id` from revision 2 on) and valid against the
 * contract. The checksum is the canonical one used by the importer.
 *
 * @extends Factory<ScriptRevision>
 */
final class ScriptRevisionFactory extends Factory
{
    private const string EXAMPLE_PATH = 'docs/contracts/examples/elevator.v1.json';

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'script_id' => Script::factory(),
            'revision' => 1,
            'schema_version' => '1.0.0',
            'payload' => fn (array $attributes): array => self::payloadFor(
                Script::query()->findOrFail($attributes['script_id']),
                (int) $attributes['revision'],
            ),
            'checksum' => fn (array $attributes): string => ScriptChecksum::forPayload($attributes['payload']),
            'imported_at' => now(),
            'warnings' => null,
        ];
    }

    /**
     * Contract-valid payload for `$script` at `$revision`.
     *
     * @return array<string, mixed>
     */
    public static function payloadFor(Script $script, int $revision = 1): array
    {
        $payload = self::example();

        if ($revision > 1) {
            $payload = ['script_id' => $script->getKey(), ...$payload];
        }

        $payload['revision'] = $revision;
        $payload['channel_id'] = $script->channel_id;
        $payload['title'] = $script->title;
        $payload['format'] = $script->format->value;

        if ($script->format === ScriptFormat::Short) {
            $payload['target_duration_sec'] = 60;
            unset($payload['shorts']);
        }

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private static function example(): array
    {
        $contents = file_get_contents(base_path(self::EXAMPLE_PATH));
        $example = is_string($contents) ? json_decode($contents, true) : null;

        if (! is_array($example)) {
            throw new RuntimeException('Contract example not found at '.self::EXAMPLE_PATH.'.');
        }

        /** @var array<string, mixed> $example */
        return $example;
    }
}
