<?php

return [
    'media' => [
        'presigned_ttl' => (int) env('MEDIA_PRESIGNED_TTL', 300),
        'export_disk' => env('MEDIA_EXPORT_DISK', 's3'),
        'export_prefix' => env('MEDIA_EXPORT_PREFIX', 'exports'),
    ],

    'features' => [
        'ftp_delivery' => filter_var(env('FEATURE_FTP_DELIVERY', false), FILTER_VALIDATE_BOOLEAN),
    ],
];
