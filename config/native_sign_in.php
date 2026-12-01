<?php

/*
|--------------------------------------------------------------------------
| Native sign-in from the apps (Sign in with Apple, Google Sign-In)
|--------------------------------------------------------------------------
|
| The apps send the ID token the platform SDK gave them to
| POST /api/v1/auth/native. Its audience must be one of these client ids:
| the app's bundle id for Apple, the iOS/Android OAuth client ids for
| Google. A comma-separated list; empty or `false` turns the provider off. Unset, Apple
| accepts the official app (es.victorfalcon.plainweek) and Google is off.
|
*/

// `false` (env() turns the word into a boolean) or empty: no client ids.
$clientIds = static fn (mixed $value): array => is_string($value)
    ? array_values(array_filter(array_map('trim', explode(',', $value))))
    : [];

return [

    'apple' => [
        'client_ids' => $clientIds(env('APPLE_CLIENT_IDS', 'es.victorfalcon.plainweek')),
    ],

    'google' => [
        'client_ids' => $clientIds(env('GOOGLE_CLIENT_IDS')),
    ],

];
