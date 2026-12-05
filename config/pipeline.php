<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Contracts
    |--------------------------------------------------------------------------
    |
    | JSON Schema files of the contracts, by major version. The files in
    | docs/contracts/ are the source of truth and are read from there, never
    | copied into app/. A script whose schema_version has a major not listed
    | here is rejected (unsupported_schema_version).
    |
    */

    'contracts' => [
        'script' => [
            1 => base_path('docs/contracts/script.schema.v1.json'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Template schemas
    |--------------------------------------------------------------------------
    |
    | Before validating visual.params against a template's params_schema, the
    | importer counts the schema applications the validation needs on the
    | actual params and rejects the scene above this limit (decision 47).
    |
    */

    'template_schema' => [
        'max_applications' => 100_000,
    ],

    /*
    |--------------------------------------------------------------------------
    | ElevenLabs models
    |--------------------------------------------------------------------------
    |
    | Capabilities per model_id (decision 61): max_chars per request, whether
    | the model understands audio tags (delivery → "[tag] ", decision 52),
    | request stitching (previous_request_ids, decision 51) and language_code.
    | The ElevenLabs docs disagree between pages; `pipeline:voice-spike`
    | confirms the values. A model missing here gets conservative defaults
    | (5000, no tags, no stitching, no language_code) and a log warning.
    |
    */

    'elevenlabs' => [
        'models' => [
            'eleven_v3' => ['max_chars' => 5_000, 'audio_tags' => true, 'stitching' => false, 'language_code' => true],
            'eleven_v4' => ['max_chars' => 100_000, 'audio_tags' => false, 'stitching' => true, 'language_code' => true],
            'eleven_multilingual_v2' => ['max_chars' => 10_000, 'audio_tags' => false, 'stitching' => true, 'language_code' => false],
            'eleven_flash_v2_5' => ['max_chars' => 40_000, 'audio_tags' => false, 'stitching' => true, 'language_code' => true],
        ],
    ],

];
