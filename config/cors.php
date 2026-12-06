<?php

return [
        'paths' => ['*'],

    'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE'],

    'allowed_origins' => [
        'https://layanan-tu-sman104.vercel.app',
        'http://localhost:5173',
    ],

    'allowed_origins_patterns' => [
        '#^https://layanan-tu-sman104.*\.vercel\.app$#',
    ],

    'allowed_headers' => ['Accept', 'Content-Type', 'Authorization'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,
];