<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    'postmark' => [
        'key' => env('POSTMARK_API_KEY'),
    ],

    'resend' => [
        'key' => env('RESEND_API_KEY'),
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

    // Push notifications (Firebase Cloud Messaging HTTP v1). Path to the
    // service-account JSON, kept outside public/. Empty = push off.
    'fcm' => [
        'credentials' => env('FIREBASE_CREDENTIALS'),
    ],

    'customer_test_otp' => [
        'enabled' => env('GOERONE_TEST_OTP_ENABLED', false),
        'mobile' => env('GOERONE_TEST_OTP_MOBILE'),
        'code' => env('GOERONE_TEST_OTP_CODE'),
    ],

    'ozilconnect' => [
        'url' => env('OZILCONNECT_API_URL'),
        'key' => env('OZILCONNECT_API_KEY'),
    ],

];
