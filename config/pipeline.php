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

];
