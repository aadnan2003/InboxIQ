<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services
    | such as Mailgun, Postmark, AWS and more. This file provides a sane
    | default location for this type of information, allowing packages
    | to have a conventional file to locate the various service
    | credentials.
    |
    */

    'postmark' => [
        'token' => env('POSTMARK_TOKEN'),
    ],

    'resend' => [
        'key' => env('RESEND_KEY'),
    ],

    'ses' => [
        'key' => env('AWS_ACCESS_KEY_ID'),
        'secret' => env('AWS_SECRET_ACCESS_KEY'),
        'region' => env('AWS_DEFAULT_REGION', 'us-east-1'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | InboxIQ ML Microservice
    |--------------------------------------------------------------------------
    |
    | Connection details for the FastAPI classification service consumed
    | by App\Services\MlClassificationService. `base_uri` defaults to the
    | Docker Compose service name (`ml-service`) so it resolves correctly
    | on the internal bridge network without any config in most setups;
    | override it in .env for local development outside Docker (e.g.
    | http://localhost:8000).
    |
    */

    'ml_service' => [
        'base_uri' => env('ML_SERVICE_URL', 'http://ml-service:8000'),
        'api_key' => env('ML_SERVICE_API_KEY'),
        'timeout' => env('ML_SERVICE_TIMEOUT', 3),
        'retries' => env('ML_SERVICE_RETRIES', 2),
    ],

];
