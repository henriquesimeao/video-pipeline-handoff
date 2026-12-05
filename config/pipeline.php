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

    /*
    |--------------------------------------------------------------------------
    | ElevenLabs models
    |--------------------------------------------------------------------------
    |
    | Capabilities per model_id (decision 61): max_chars per request, whether
    | the model understands audio tags (delivery → "[tag] ", decision 52),
    | request stitching (previous_request_ids, decision 51), language_code,
    | and credits_per_char (credits billed per character sent, decision 64).
    | The ElevenLabs docs disagree between pages; `pipeline:voice-spike`
    | confirms the values. A model missing here gets conservative defaults
    | (5000, no tags, no stitching, no language_code, 1 credit per char) and
    | a log warning.
    |
    */

    'elevenlabs' => [
        'models' => [
            'eleven_v3' => ['max_chars' => 5_000, 'audio_tags' => true, 'stitching' => false, 'language_code' => true, 'credits_per_char' => 1.0],
            'eleven_v4' => ['max_chars' => 100_000, 'audio_tags' => false, 'stitching' => true, 'language_code' => true, 'credits_per_char' => 1.0],
            'eleven_multilingual_v2' => ['max_chars' => 10_000, 'audio_tags' => false, 'stitching' => true, 'language_code' => false, 'credits_per_char' => 1.0],
            'eleven_flash_v2_5' => ['max_chars' => 40_000, 'audio_tags' => false, 'stitching' => true, 'language_code' => true, 'credits_per_char' => 0.5],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Background music (ElevenLabs Music)
    |--------------------------------------------------------------------------
    |
    | One track per video from the script's `music` (decisions 74 and 80),
    | looped with a crossfade in the mix. `music_v2_5` is always sent
    | (`music_v1`, the API default, is deprecated on 2027-01-31).
    | `length_ms` must be between 3 000 and 600 000. Music consumes the
    | subscription's credits (about `credits_per_minute`, to be confirmed),
    | recorded at the `music-credit` price and subject to the same quota as
    | the voice (decision 60). `timeout` is the HTTP timeout of the compose
    | call in seconds (composing takes longer than speech); the job runs on
    | queue `music` of the `redis-long` connection, whose `retry_after` and
    | Horizon timeout are sized for it (GenerateMusic::TIMEOUT_SECONDS).
    |
    */

    'music' => [
        'model_id' => 'music_v2_5',
        'length_ms' => 150_000,
        'credits_per_minute' => 900,
        'output_format' => 'mp3_48000_192',
        'timeout' => 300,
    ],

    /*
    |--------------------------------------------------------------------------
    | Scene images (Gemini)
    |--------------------------------------------------------------------------
    |
    | Images of the ai_image, stock and ai_video scenes (decisions 72, 76, 77).
    | image_size: 1K, 2K or 4K (uppercase K, as the API expects).
    |
    | Cost by the real tokens of the response (decision 88), at three prices
    | per "1M tokens" in provider_prices, sku derived from the model:
    | "<model>-input", "<model>-output-text" (text and thinking) and
    | "<model>-output-image". image_tokens: output tokens of one image per
    | size; estimated_thought_tokens / estimated_input_tokens: used for the
    | estimate before a call and when a response has no usage.
    |
    */

    'visuals' => [
        'model' => 'gemini-nano-banana-2.1',
        'image_size' => '1K',
        'image_tokens' => ['1K' => 1120, '2K' => 1680, '4K' => 3780],
        'estimated_thought_tokens' => 400,
        'estimated_input_tokens' => 100,
        // generation_config.thinking_level: minimal | medium | high; null = not sent (model default, medium). Minimal by decision 95.
        'thinking_level' => 'minimal',
    ],

];
