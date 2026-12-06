<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Template;
use Illuminate\Database\Seeder;

/**
 * Global templates needed to import the contract example (decision 27), the `lottie` template (decision 107) and the
 * `generated_animation` template of the animation pilot (decision 110). Runs in every environment.
 *
 * Idempotent: creates a template only when no global with that key exists (soft-deleted ones included),
 * and never overwrites a schema edited in the panel.
 */
final class TemplateSeeder extends Seeder
{
    private const string JSON_SCHEMA_DIALECT = 'https://json-schema.org/draft/2020-12/schema';

    public function run(): void
    {
        foreach ($this->templates() as $key => $paramsSchema) {
            Template::withTrashed()
                ->whereNull('channel_id')
                ->firstOrCreate(['key' => $key], ['params_schema' => $paramsSchema]);
        }
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function templates(): array
    {
        $identifier = ['type' => 'string', 'pattern' => '^[a-z0-9_]+$'];

        return [
            'timeline' => [
                '$schema' => self::JSON_SCHEMA_DIALECT,
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['year', 'label'],
                'properties' => [
                    'year' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 20],
                    'label' => ['type' => 'string', 'minLength' => 1, 'maxLength' => 120],
                ],
            ],
            'labeled_diagram' => [
                '$schema' => self::JSON_SCHEMA_DIALECT,
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['diagram'],
                'properties' => [
                    'diagram' => $identifier,
                    'highlight' => $identifier,
                ],
            ],
            // Decision 107: plays a Lottie/dotLottie animation of the library (`animations`), picked by its key.
            'lottie' => [
                '$schema' => self::JSON_SCHEMA_DIALECT,
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['animation'],
                'properties' => [
                    'animation' => ['type' => 'string', 'pattern' => '^[a-z0-9_]+$', 'maxLength' => 64],
                    'layout' => ['enum' => ['full', 'right'], 'default' => 'full'],
                ],
            ],
            // Decision 110: a scene drawn by a HyperFrames page that Claude writes from the brief (pilot only for now:
            // `pipeline:animation-pilot`; planning a video with it is refused until the pipeline step exists).
            'generated_animation' => [
                '$schema' => self::JSON_SCHEMA_DIALECT,
                'type' => 'object',
                'additionalProperties' => false,
                'required' => ['brief'],
                'properties' => [
                    'brief' => ['type' => 'string', 'minLength' => 20, 'maxLength' => 1500],
                    'layout' => ['enum' => ['full', 'right'], 'default' => 'full'],
                ],
            ],
        ];
    }
}
