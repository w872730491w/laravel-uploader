<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Forbidden Executable Extensions
    |--------------------------------------------------------------------------
    |
    | File extensions that are always rejected regardless of scene or database
    | configuration, preventing executable uploads on local or cloud storage.
    |
    */
    'forbidden_extensions' => [
        'php',
        'phtml',
        'phar',
        'exe',
        'sh',
        'bat',
        'cmd',
        'ps1',
        'dll',
        'so',
    ],

    /*
    |--------------------------------------------------------------------------
    | Local Direct Upload Endpoint
    |--------------------------------------------------------------------------
    |
    | Named route used by the local driver when generating presigned upload
    | descriptors. May be overridden per-call via PresignRequest::$localUploadUrl.
    |
    */
    'local_upload_route' => 'uploader.local',
];
