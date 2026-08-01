<?php
// config/auth.php

return [
    'defaults' => [
        'guard'     => 'web',
        'passwords' => 'users',
    ],

    'guards' => [
        'web' => [
            'driver'   => 'session',
            'provider' => 'users',
        ],

        // Merchant panel guard
        'merchant' => [
            'driver'   => 'session',
            'provider' => 'merchants',
        ],

        // Merchant API guard (stateless)
        'merchant_api' => [
            'driver'   => 'token',
            'provider' => 'merchants',
            'hash'     => false,
        ],

        // Admin guard
        'admin' => [
            'driver'   => 'session',
            'provider' => 'admins',
        ],
    ],

    'providers' => [
        'users' => [
            'driver' => 'eloquent',
            'model'  => App\Models\User::class,
        ],

        'merchants' => [
            'driver' => 'eloquent',
            'model'  => App\Models\Merchant::class,
        ],

        'admins' => [
            'driver' => 'eloquent',
            'model'  => App\Models\AdminUser::class,
        ],
    ],

    'passwords' => [
        'users' => [
            'provider' => 'users',
            'table'    => 'password_reset_tokens',
            'expire'   => 60,
            'throttle' => 60,
        ],

        'merchants' => [
            'provider' => 'merchants',
            'table'    => 'password_reset_tokens',
            'expire'   => 60,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => 10800,
];