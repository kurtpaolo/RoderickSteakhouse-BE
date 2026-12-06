<?php

use App\Models\User;

return [
    'passwords' => null,
    'defaults' => [
        'guard' => env('AUTH_GUARD', 'web'),
    ],
    'guards' => [
        'web' => [
            'driver' => 'session',
            'provider' => 'users',
        ],
    ],
    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', User::class),
        ],
    ],
];
