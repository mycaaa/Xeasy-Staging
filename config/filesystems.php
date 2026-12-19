<?php

return [

    // S3-FOLDER-01: folder of new claim files per company (App\Support\ClaimStorage); old files stay in Expense/
    // (VNR, Nursery) and VVNR_Expense/ (VVNR) and are still found there
    'claim_prefixes' => [
        1 => env('CLAIM_FILES_PREFIX_VNR', 'xeasy'),
        11 => env('CLAIM_FILES_PREFIX_VVNR', 'xeasy_vvnr'),
    ],
    'claim_prefix_default' => env('CLAIM_FILES_PREFIX_DEFAULT', 'xeasy'),
    // S3-MGR-01 (19 Dec 2026): the bucket is shared with other applications (Connect, Recruitment, vendor documents...);
    // File Storage (S3) shows and changes only Xeasy's own folders
    's3_manager_folders' => array_values(array_filter(array_map('trim', explode(',', (string) env('S3_MANAGER_FOLDERS', 'Expense,VVNR_Expense,xeasy,xeasy_vvnr'))))),
    // look for a file under the other folders when it is not at the path asked for
    'claim_resolve' => env('CLAIM_FILES_RESOLVE', true),


    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        // FILES-01 (UAT-03): claim-stage / Focus exports, downloaded only through /exports/download/{file}
        'private_exports' => [
            'driver' => 'local',
            'root' => storage_path('app/private_exports'),
            'visibility' => 'private',
            'serve' => false,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/') . '/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],
        // TEST-S3-01 (10 Nov 2026): on a test server without the bucket, CLAIM_FILES_LOCAL=true keeps the
        // claim files in storage/app/s3_local under the same keys (Expense/{year}/{emp}/...), shown only to
        // logged-in users through /s3-local/{path}. Never set on live: live keeps the S3 bucket.
        's3' => env('CLAIM_FILES_LOCAL', false) ? [
            'driver' => 'local',
            'root' => storage_path('app/s3_local'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/') . '/s3-local',
            'visibility' => 'private',
            'permissions' => ['file' => ['public' => 0664, 'private' => 0660], 'dir' => ['public' => 0775, 'private' => 0770]],
            'serve' => false,
            'throw' => false,
            'report' => false,
        ] : [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT') ? env('AWS_URL') : null,
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            // S3-SEC-01: bucket with public access blocked -> files are shown through signed links that expire
            'private_bucket' => (bool) env('AWS_PRIVATE_BUCKET', false),
            'url_minutes' => (int) env('AWS_URL_MINUTES', 60),
            // S3-TIMEOUT-01 (19 Dec 2026): without limits a stalled S3 connection held app lists (Drafts, Closed months)
            // for about 4.4 minutes (262-265 s, four times on 19 Dec). 60 s still allows a 10 MB photo upload.
            'http' => ['connect_timeout' => 5, 'timeout' => 60],
        ],
        'hrims_s3' => [
            'driver' => 's3',
            'key' => env('HRIMS_AWS_ACCESS_KEY_ID'),
            'secret' => env('HRIMS_AWS_SECRET_ACCESS_KEY'),
            'region' => env('HRIMS_AWS_DEFAULT_REGION', 'ap-south-1'),
            'bucket' => env('HRIMS_AWS_BUCKET'),
            'use_path_style_endpoint' => env('HRIMS_AWS_USE_PATH_STYLE_ENDPOINT', false),
        ],


    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
