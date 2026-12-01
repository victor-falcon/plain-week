<?php

namespace App\Auth\Native;

use RuntimeException;

/**
 * A native sign-in we turn down; `$reason` is the `error` the app gets back.
 */
final class NativeSignInRefused extends RuntimeException
{
    /** The ID token is malformed, badly signed, expired, for another app, or its nonce does not match. */
    public const string INVALID_TOKEN = 'invalid_token';

    /** The provider's keys could not be fetched: try again later. */
    public const string PROVIDER_UNAVAILABLE = 'temporarily_unavailable';

    /** The provider sent no email address. */
    public const string MISSING_EMAIL = 'missing_email';

    /** The provider has not verified the email address. */
    public const string UNVERIFIED_EMAIL = 'unverified_email';

    /** The local account with this email is linked to another identity at the same provider. */
    public const string LINKED_ELSEWHERE = 'linked_elsewhere';

    /** No local account, and sign-up is closed (REGISTRATION_ENABLED=false). */
    public const string REGISTRATION_CLOSED = 'registration_closed';

    /** The account has two-factor on: the app signs in through the browser (OAuth), where the challenge is. */
    public const string TWO_FACTOR_REQUIRED = 'two_factor_required';

    public function __construct(public readonly string $reason, string $detail = '')
    {
        parent::__construct(trim("Native sign-in refused: {$reason}. {$detail}"));
    }

    /**
     * The HTTP status the app gets: 401 for a token that proves nothing, 503 when the provider can't be reached, 403
     * for an identity we won't sign in.
     */
    public function status(): int
    {
        return match ($this->reason) {
            self::INVALID_TOKEN => 401,
            self::PROVIDER_UNAVAILABLE => 503,
            default => 403,
        };
    }
}
