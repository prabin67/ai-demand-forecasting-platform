<?php

return [
    'python' => [
        'enabled' => env('FORECAST_PYTHON_ENABLED', false),
        'url' => env('FORECAST_PYTHON_URL', 'http://127.0.0.1:8001'),
        'token' => env('FORECAST_PYTHON_TOKEN'),
        'timeout' => 30,
    ],
    'selection' => [
        'windows' => 3,
        'length' => 12,
        'step' => 4,
    ],
];
