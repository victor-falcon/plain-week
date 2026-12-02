<?php

/*
|--------------------------------------------------------------------------
| Sign in with Google and Sign in with Apple on the web
|--------------------------------------------------------------------------
|
| "Continue with Google" and "Continue with Apple" on the login and sign-up
| pages, signing into the same account as the native apps' sign-in
| (config/native_sign_in.php). Each provider shows only once all of its
| values are set. Unlike single sign-on, both also work in SaaS mode.
|
*/

return [

    // A Google OAuth client of type "Web application" (not the Google Calendar one), with the redirect URI
    // APP_URL/auth/google/callback.
    'google' => [
        'client_id' => env('GOOGLE_LOGIN_CLIENT_ID') ?: null,
        'client_secret' => env('GOOGLE_LOGIN_CLIENT_SECRET') ?: null,
    ],

    // A Services ID with Sign in with Apple, its return URL APP_URL/auth/apple/callback, and a Sign in with Apple key
    // of the same team: its id and the .p8 file's PEM contents (literal `\n` escapes are turned into line breaks).
    'apple' => [
        'client_id' => env('APPLE_WEB_CLIENT_ID') ?: null,
        'team_id' => env('APPLE_TEAM_ID') ?: null,
        'key_id' => env('APPLE_KEY_ID') ?: null,
        'private_key' => is_string(env('APPLE_PRIVATE_KEY')) && env('APPLE_PRIVATE_KEY') !== ''
            ? str_replace('\n', "\n", env('APPLE_PRIVATE_KEY'))
            : null,
    ],

];
