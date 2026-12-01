<?php

namespace App\Auth;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Passport\Passport;

/**
 * Drops every way into an account: password, remember token, two-factor, passkeys, sessions, app and agent tokens
 * and pending authorization codes. For an account whose email was never verified, when the address's proven owner
 * signs in through an identity provider: whoever registered it before may still hold a way in ("pre-hijacking").
 * The caller saves the user.
 */
final class RevokeCredentials
{
    public function __invoke(User $user): void
    {
        $user->forceFill([
            'password' => null,
            'remember_token' => Str::random(60),
            'two_factor_secret' => null,
            'two_factor_recovery_codes' => null,
            'two_factor_confirmed_at' => null,
        ]);

        $user->passkeys()->delete();

        // App and agent tokens (their refresh tokens go with them) and pending authorization codes.
        Passport::token()->newQuery()->where('user_id', $user->getKey())->delete();
        Passport::authCode()->newQuery()->where('user_id', $user->getKey())->delete();

        if (config('session.driver') === 'database') {
            DB::table(config()->string('session.table', 'sessions'))->where('user_id', $user->getKey())->delete();
        }
    }
}
