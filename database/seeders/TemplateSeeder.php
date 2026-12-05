<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Template;
use Illuminate\Database\Seeder;

/**
 * Global templates needed to import the contract example (decision 27). Runs in every environment.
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
        ];
    }
}
