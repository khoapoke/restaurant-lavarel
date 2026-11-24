<?php

return [
    /*
    |--------------------------------------------------------------------------
    | MongoDB Connection URI
    |--------------------------------------------------------------------------
    */
    'uri' => env('MONGODB_URI', 'mongodb://admin:password123@127.0.0.1:27017/?authSource=admin'),

    /*
    |--------------------------------------------------------------------------
    | Default MongoDB Database Name
    |--------------------------------------------------------------------------
    */
    'database' => env('MONGODB_DATABASE', 'restaurant_reviews'),

    /*
    |--------------------------------------------------------------------------
    | Driver / Connection Options
    |--------------------------------------------------------------------------
    */
    'options' => [
        'connectTimeoutMS' => (int) env('MONGODB_CONNECT_TIMEOUT_MS', 3000),
        'serverSelectionTimeoutMS' => (int) env('MONGODB_SERVER_SELECTION_TIMEOUT_MS', 3000),
    ],
];
