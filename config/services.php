<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Resend, Postmark, AWS, and more. This file provides the de facto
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

    // Google Calendar sync (Settings › Integrations). Hidden everywhere while either value is empty.
    'google' => [
        'client_id' => env('GOOGLE_CLIENT_ID'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET'),
    ],

    // Google Play purchases from the Android app (SaaS mode, docs/saas.md#google-play). Off while there are no
    // service account credentials: either the key's JSON itself or the path of its file.
    // App Store purchases from the iOS app (SaaS mode, docs/saas.md#app-store). Verified offline against Apple's root
    // certificate, bundled in the repository. `sandbox`: also accept Sandbox purchases (App Review and TestFlight buy in
    // the Sandbox against the production server); they cost nothing, so turn it off when free test plans matter.
    'app_store' => [
        'bundle_id' => env('APP_STORE_BUNDLE_ID', 'es.victorfalcon.plainweek'),
        'sandbox' => (bool) env('APP_STORE_SANDBOX', true),
        'root_certificate' => resource_path('certificates/AppleRootCA-G3.cer'),
    ],

    'google_play' => [
        'package_name' => env('GOOGLE_PLAY_PACKAGE_NAME', 'com.victorfalcon.plainweek'),
        'service_account_json' => env('GOOGLE_PLAY_SERVICE_ACCOUNT_JSON'),
        'service_account_path' => env('GOOGLE_PLAY_SERVICE_ACCOUNT_PATH'),
        // The secret in the Pub/Sub push subscription's URL (`/google-play/rtdn?token=…`).
        'rtdn_token' => env('GOOGLE_PLAY_RTDN_TOKEN'),
    ],

    // Web Push notifications (Settings › Notifications). Off while any value is empty; keys are base64url VAPID keys.
    'webpush' => [
        'public_key' => env('VAPID_PUBLIC_KEY'),
        'private_key' => env('VAPID_PRIVATE_KEY'),
        'subject' => env('VAPID_SUBJECT'),
    ],

    'slack' => [
        'notifications' => [
            'bot_user_oauth_token' => env('SLACK_BOT_USER_OAUTH_TOKEN'),
            'channel' => env('SLACK_BOT_USER_DEFAULT_CHANNEL'),
        ],
    ],

];
