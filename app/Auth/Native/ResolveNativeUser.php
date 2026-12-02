<?php

namespace App\Auth\Native;

use App\Actions\Fortify\CreateNewUser;
use App\Auth\Registration;
use App\Auth\RevokeCredentials;
use App\Models\SocialAccount;
use App\Models\User;
use Illuminate\Auth\Events\Registered;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finds the local account for an Apple or Google identity, linking or creating it when allowed. The same rules as
 * single sign-on (`App\Auth\Oidc\ResolveOidcUser`):
 *
 * 1. The account already linked to this provider and `sub` (`social_accounts`).
 * 2. Otherwise the account with the same email, only when the provider verified it. It is then linked, unless it is
 *    already linked to another identity at this provider. An account whose own email was never verified loses every
 *    credential set before ("pre-hijacking", `RevokeCredentials`).
 * 3. Otherwise a new password-less account, only while sign-up is open and the provider verified the email (an
 *    unverified address could be someone else's, who could then never link it). Apple sends the name only to the
 *    app and only the first time, so the app passes it along as `$name`.
 *
 * An account with two-factor on is refused before anything is linked: the app has no way to pass the challenge, so it
 * signs in through the browser (OAuth) instead. The web sign-in with Google and Apple (`SocialLoginController`) shares
 * these rules with `$allowTwoFactor`: it sends such an account through Fortify's challenge instead.
 */
final class ResolveNativeUser
{
    public function __construct(
        private readonly Request $request,
        private readonly RevokeCredentials $revokeCredentials,
    ) {}

    /**
     * @throws NativeSignInRefused
     */
    public function __invoke(NativeIdentity $identity, ?string $name = null, bool $allowTwoFactor = false): User
    {
        try {
            return $this->resolve($identity, $name, $allowTwoFactor);
        } catch (UniqueConstraintViolationException) {
            // Two first sign-ins at once: the other one created or linked the account.
            return $this->resolve($identity, $name, $allowTwoFactor);
        }
    }

    private function resolve(NativeIdentity $identity, ?string $name, bool $allowTwoFactor): User
    {
        $linked = SocialAccount::query()
            ->where('provider', $identity->provider)
            ->where('subject', $identity->subject)
            ->first()
            ?->user;

        if ($linked !== null) {
            return $allowTwoFactor ? $linked : self::withoutTwoFactor($linked);
        }

        $email = Str::lower(trim((string) $identity->email));

        if ($email === '' || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new NativeSignInRefused(NativeSignInRefused::MISSING_EMAIL);
        }

        $existing = User::query()->whereRaw('lower(email) = ?', [$email])->first();

        if ($existing !== null) {
            return $this->link($allowTwoFactor ? $existing : self::withoutTwoFactor($existing), $identity);
        }

        if (! Registration::open()) {
            throw new NativeSignInRefused(NativeSignInRefused::REGISTRATION_CLOSED);
        }

        if (! $identity->emailVerified) {
            throw new NativeSignInRefused(NativeSignInRefused::UNVERIFIED_EMAIL);
        }

        return DB::transaction(function () use ($identity, $email, $name): User {
            $user = new User;
            $user->forceFill([
                'name' => Str::limit(self::name($identity, $name, $email), 255, ''),
                'email' => $email,
                'password' => null,
                'email_verified_at' => now(),
                'locale' => $this->request->getPreferredLanguage(CreateNewUser::LOCALES),
            ])->save();

            $user->socialAccounts()->create(['provider' => $identity->provider, 'subject' => $identity->subject]);

            event(new Registered($user));

            return $user;
        });
    }

    private function link(User $existing, NativeIdentity $identity): User
    {
        if (! $identity->emailVerified) {
            throw new NativeSignInRefused(NativeSignInRefused::UNVERIFIED_EMAIL);
        }

        if ($existing->socialAccounts()->where('provider', $identity->provider)->exists()) {
            throw new NativeSignInRefused(NativeSignInRefused::LINKED_ELSEWHERE);
        }

        return DB::transaction(function () use ($existing, $identity): User {
            if ($existing->email_verified_at === null) {
                ($this->revokeCredentials)($existing);
            }

            $existing->forceFill(['email_verified_at' => $existing->email_verified_at ?? now()])->save();
            $existing->socialAccounts()->create(['provider' => $identity->provider, 'subject' => $identity->subject]);

            return $existing;
        });
    }

    private static function withoutTwoFactor(User $user): User
    {
        if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
            throw new NativeSignInRefused(NativeSignInRefused::TWO_FACTOR_REQUIRED);
        }

        return $user;
    }

    private static function name(NativeIdentity $identity, ?string $name, string $email): string
    {
        $name = trim((string) ($name ?? $identity->name ?? ''));

        return $name !== '' ? $name : Str::before($email, '@');
    }
}
