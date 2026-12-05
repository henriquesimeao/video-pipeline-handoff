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
    | importer counts the work units the validation needs on the actual params
    | of all scenes and rejects the import above this limit (decisions 47, 62
    | and 65).
    |
    */

    'template_schema' => [
        'max_applications' => 1_000_000,
    ],

];
