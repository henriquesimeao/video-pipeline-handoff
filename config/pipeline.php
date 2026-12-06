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
        // Input tokens of each reference image sent with a character scene's prompt (decision 104); estimate only.
        'estimated_input_image_tokens' => 1120,
        // Reference images above this size are sent as a JPEG with the longest side at 1536 px (decision 104, T18f).
        'max_reference_image_bytes' => 7_340_032,
        // Sum of the reference images of one request: above it every reference is downscaled (Gemini's inline limit is ~20 MB).
        'max_reference_total_bytes' => 12_582_912,
        // generation_config.thinking_level: minimal | medium | high; null = not sent (model default, medium). Minimal by decision 95.
        'thinking_level' => 'minimal',
    ],

    /*
    |--------------------------------------------------------------------------
    | Render (HyperFrames)
    |--------------------------------------------------------------------------
    |
    | Scene renders and the final assembly (decisions 67, 75, 86, 90, 92).
    | fps: frame rate of every scene and of the final video. Scenes are cut in
    | the middle of each pause and aligned to whole frames; the fade of each
    | side of a pause is half of it, at most max_fade_ms. The video goes on
    | for tail_ms after the last word (the assembly pads the narration with
    | silence); the last scene fades out over min(max_fade_ms, tail_ms).
    | Scenes render at scene_quality / scene_video_bitrate (intermediate
    | files; /assemblies does the delivery encode); both are part of the
    | scene's input hash. The jobs poll the service every poll_seconds; a job
    | fails after max_wait_seconds of running in the service (from its
    | started_at) or max_queue_wait_seconds waiting in the service's queue
    | (from the submit). seconds_per_video_second feeds the time estimate of
    | «Renderizar» (measured ~2 s per second, T14a); health_cache_seconds
    | caches the service's /health answer. min_free_gb mirrors the renderer's
    | RENDER_MIN_FREE_GB (shown in the «Renderizar» modal; the service
    | enforces it).
    |
    */

    'render' => [
        'fps' => 30,
        'max_fade_ms' => 350,
        'tail_ms' => (int) env('RENDER_TAIL_MS', 1_000),
        'scene_quality' => 'high',
        'scene_video_bitrate' => '20M',
        'poll_seconds' => 10,
        'max_wait_seconds' => 7_200,
        'max_queue_wait_seconds' => 21_600,
        'seconds_per_video_second' => 2,
        'health_cache_seconds' => 30,
        'min_free_gb' => (int) env('RENDER_MIN_FREE_GB', 10),
    ],

    /*
    |--------------------------------------------------------------------------
    | Character clips (Gemini Omni Flash)
    |--------------------------------------------------------------------------
    |
    | Video clips of a reference character (decision 104), for now only through
    | `pipeline:clip-spike`. omni_model: model id of the Interactions API.
    | omni_timeout_seconds: HTTP timeout of the generation call, and the
    | longest wait of a `delivery: uri` clip, ONE deadline shared by polling the
    | file until ACTIVE (every omni_poll_seconds) and downloading it.
    | omni_max_response_bytes / omni_max_video_bytes: largest interaction
    | answer and largest clip accepted. Cost by tokens at three prices per "1M tokens" in
    | provider_prices, sku derived from the model: "<model>-input",
    | "<model>-output-video" (video with its audio) and "<model>-output-text"
    | (text and thinking). omni_video_tokens_per_second: output tokens per
    | second of video by resolution, for the estimate;
    | omni_estimated_input_tokens (prompt) and
    | omni_estimated_tokens_per_reference_image: input of the estimate.
    |
    */

    'character' => [
        'omni_model' => 'gemini-omni-1.2-flash',
        'omni_timeout_seconds' => 600,
        'omni_poll_seconds' => 5,
        'omni_max_response_bytes' => 72 * 1024 * 1024,
        'omni_max_video_bytes' => 48 * 1024 * 1024,
        'omni_video_tokens_per_second' => ['360p' => 1931, '720p' => 5792, '1080p' => 8688],
        'omni_estimated_input_tokens' => 100,
        'omni_estimated_tokens_per_reference_image' => 1120,
    ],

    /*
    |--------------------------------------------------------------------------
    | Custom animation pilot (Claude)
    |--------------------------------------------------------------------------
    |
    | `pipeline:animation-pilot` (decision 110): Claude writes the HyperFrames
    | page of one scene (`generated_animation`). model / effort: the Messages
    | API model id and `output_config.effort` (low, medium, high or xhigh; env
    | ANIMATION_EFFORT; medium because at high the thinking used the whole
    | output budget and no page was written); max_tokens: output cap of one
    | call, thinking included (env ANIMATION_MAX_TOKENS, 1 000–128 000);
    | max_attempts: calls per run (the first + corrections).
    | estimated_output_tokens (env ANIMATION_ESTIMATED_OUTPUT_TOKENS) and
    | chars_per_token feed the estimate shown
    | before each call (input ≈ characters / chars_per_token); the ledger
    | records the real usage at the `anthropic` prices `<model>-input` and
    | `<model>-output` (per 1M tokens). render_wait_seconds: longest wait for
    | the MP4 of one attempt once the service runs it; queue_wait_seconds:
    | longest wait while it is still queued in the service (not counted in
    | render_wait_seconds); both polled every render_poll_seconds.
    | snapshot_fractions: where the 3 stills are taken (share of the scene).
    | output_path: where the run's files are copied (gitignored `/spikes/`).
    |
    */

    'animation' => [
        'model' => 'claude-opus-5-5',
        'effort' => env('ANIMATION_EFFORT', 'medium'),
        'max_tokens' => env('ANIMATION_MAX_TOKENS', 64_000),
        'max_attempts' => 3,
        'estimated_output_tokens' => env('ANIMATION_ESTIMATED_OUTPUT_TOKENS', 24_000),
        'chars_per_token' => 3.5,
        'render_wait_seconds' => 900,
        'queue_wait_seconds' => 3600,
        'render_poll_seconds' => 3,
        'snapshot_fractions' => [0.1, 0.5, 0.9],
        'output_path' => base_path('spikes/generated'),
    ],

];
