<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    /*
     * Text-to-speech (decisions 50-53, 61). The key lives only in .env; it is sent in the
     * `xi-api-key` header and never logged.
     */
    'elevenlabs' => [
        'key' => env('ELEVENLABS_API_KEY'),
        'base_url' => 'https://api.elevenlabs.io',
        'timeout' => 120,
    ],

    /*
     * Internal HyperFrames render service (decisions 16, 79): compose service `renderer`, no host port.
     * The token is shared with the service (RENDERER_TOKEN in .env) and never logged. `timeout` covers
     * submit/status calls; snapshots run synchronously, so they get `snapshot_timeout` (above the
     * service's own 180 s limit). `templates_path` is the HyperFrames templates folder as the app and
     * Horizon containers see it (`./renderer/templates` mounted read-only, compose.yaml); T14c copies
     * the template of each scene from there into the scene's composition folder on the media volume.
     */
    'renderer' => [
        'url' => env('RENDERER_URL', 'http://renderer:8080'),
        'token' => env('RENDERER_TOKEN'),
        'timeout' => 30,
        'snapshot_timeout' => 200,
        'templates_path' => env('RENDERER_TEMPLATES_PATH', '/srv/renderer/templates/hyperframes'),
    ],

    /*
     * Scene images with Gemini (decisions 72, 76, 77). The key lives only in .env; it is sent in the
     * `x-goog-api-key` header and never logged. `api_revision` goes in the `Api-Revision` header.
     */
    'gemini' => [
        'key' => env('GEMINI_API_KEY'),
        'base_url' => 'https://generativelanguage.googleapis.com',
        'api_revision' => '2026-05-20',
        'timeout' => 120,
    ],

    /*
     * Claude (Anthropic) for the custom animation pilot (decision 110), through the official SDK. The key lives only
     * in .env and is never logged. `timeout` is the whole HTTP call in seconds (the answer is streamed; a page of
     * ~24 000 output tokens takes minutes).
     */
    'anthropic' => [
        'key' => env('ANTHROPIC_API_KEY'),
        'base_url' => 'https://api.anthropic.com',
        'timeout' => 900,
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
