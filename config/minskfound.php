<?php

return [
    'frontend_url' => env('FRONTEND_URL', env('APP_URL', 'http://localhost:8000')),
    'display_timezone' => 'Europe/Minsk',
    'demo_password' => env('DEMO_PASSWORD'),
    'token_ttl_minutes' => 120,
    'photo_retention_days' => 30,
    'rates' => [
        'auth' => 5,
        'registration' => 5,
        'password_reset' => 5,
        'responses' => 10,
        'reports' => 5,
        'contact' => 20,
    ],
];
