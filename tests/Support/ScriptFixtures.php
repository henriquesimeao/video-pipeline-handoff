<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Models\Channel;
use App\Models\Character;
use Database\Seeders\TemplateSeeder;
use RuntimeException;

/**
 * Builds the contract example and the records it needs, for the importer tests.
 */
final class ScriptFixtures
{
    /** `channel_id` of `docs/contracts/examples/elevator.v1.json`. */
    public const string EXAMPLE_CHANNEL_ID = '019af3c2-7b1c-7d2e-8f3a-5c6d7e8f9a0b';

    /** Poses used by the example's scenes. */
    public const array EXAMPLE_POSES = ['pointing', 'explaining', 'thinking', 'waving'];

    public static function exampleJson(): string
    {
        $json = file_get_contents(base_path('docs/contracts/examples/elevator.v1.json'));

        if (! is_string($json)) {
            throw new RuntimeException('Contract example not found.');
        }

        return $json;
    }

    /**
     * The example decoded as associative arrays, ready to be mutated.
     *
     * @return array<string, mixed>
     */
    public static function example(): array
    {
        /** @var array<string, mixed> */
        return json_decode(self::exampleJson(), true, 512, JSON_THROW_ON_ERROR);
    }

    /**
     * The example after `$mutate` changed it, as JSON text. Use `new stdClass` for an empty object `{}`.
     *
     * @param  callable(array<string, mixed>): array<string, mixed>  $mutate
     */
    public static function mutated(callable $mutate): string
    {
        return self::encode($mutate(self::example()));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function encode(array $payload): string
    {
        return json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Global templates from the seeder plus the example's channel (fixed id, en-US) and its character.
     *
     * @param  list<string>|null  $poses  character poses; null = channel without character
     */
    public static function exampleChannel(?array $poses = self::EXAMPLE_POSES): Channel
    {
        (new TemplateSeeder)->run();

        $factory = Channel::factory();
        if ($poses !== null) {
            $factory = $factory->withCharacter(Character::factory()->withPoses($poses)->create(['name' => 'Guia']));
        }

        return $factory->create(['id' => self::EXAMPLE_CHANNEL_ID, 'name' => 'Canal Exemplo', 'language' => 'en-US']);
    }
}
