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

    'billing' => [
        'email' => env('BILLING_EMAIL', 'billing@example.com'),
    ],

    'ollama' => [
        'url' => env('OLLAMA_URL', 'http://localhost:11434'),
        'model' => env('OLLAMA_MODEL', 'llama3.2'),
    ],

    'ocr' => [
        'enabled' => env('OCR_ENABLED', true),
        'language' => env('OCR_LANGUAGE', 'fra+eng'),
    ],

    'asaci' => [
        'base_url' => env('ASACI_BASE_URL', 'https://api.asaci.ci'),
    ],

    /*
    | API « provider » de la plateforme ASACI : affaires nouvelles, avenants, prime et paiement.
    | L'adresse et les identifiants du cabinet sont saisis dans Paramètres › Connexion ASACI.
    */
    'asaci_platform' => [
        'timeout' => (int) env('ASACI_PLATFORM_TIMEOUT', 30),
        'user_agent' => env('ASACI_PLATFORM_USER_AGENT'),
    ],

];
