<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Livewire (only what differs from the package defaults)
|--------------------------------------------------------------------------
|
| Livewire merges this file with its own config one level deep, so a key set
| here replaces the whole package block of that key. Everything not listed
| keeps the package default.
|
| temporary_file_upload: the character reference images are accepted up to
| 20 MB (decision 100, `CharacterImages::MAX_BYTES`), above Livewire's default
| of 12 MB. Only `rules` changes; the other entries repeat the package defaults.
|
*/

return [

    'temporary_file_upload' => [
        'disk' => env('LIVEWIRE_TEMPORARY_FILE_UPLOAD_DISK'),
        'rules' => ['required', 'file', 'max:20480'],
        'directory' => null,
        'middleware' => null,
        'preview_mimes' => [
            'png', 'gif', 'bmp', 'svg', 'wav', 'mp4',
            'mov', 'avi', 'wmv', 'mp3', 'm4a',
            'jpg', 'jpeg', 'mpga', 'webp', 'wma',
        ],
        'max_upload_time' => 5,
        'cleanup' => true,
    ],

];
