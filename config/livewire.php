<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Temporary File Uploads
    |--------------------------------------------------------------------------
    |
    | A chosen photo, receipt or member import waits here until its form is
    | saved. These are personal data, so they wait on the server's own private
    | disk whatever the default disk is, never in the bucket with a public URL
    | (ADR 0088). Files left behind are deleted after a day, which Livewire
    | does on a local disk only. The rest is as Livewire sets it.
    |
    */

    'temporary_file_upload' => [
        'disk' => 'local',
        'rules' => null,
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
