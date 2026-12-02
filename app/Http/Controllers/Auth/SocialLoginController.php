<?php

namespace App\Http\Controllers\Auth;

use App\Auth\IdentityProviderLogin;
use App\Auth\Native\NativeIdentity;
use App\Auth\Native\NativeProvider;
use App\Auth\Native\NativeSignInRefused;
use App\Auth\Native\ResolveNativeUser;
use App\Auth\Native\VerifyIdToken;
use App\Auth\Social\SocialLogin;
use App\Auth\Social\SocialLoginClient;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Laravel\Fortify\Fortify;
use Throwable;

/**
 * "Continue with Google" and "Continue with Apple" on the web (`/auth/{provider}/redirect` → the provider →
 * `/auth/{provider}/callback`), signing into the same account as the native apps' sign-in (`ResolveNativeUser`, the
 * same `social_accounts`). A signed-in account linked to the provider can also re-authenticate there instead of
 * typing a password (`?confirm=1`). See docs/architecture.md, "Sign in with Google and Apple on the web".
 *
 * Apple posts its answer back from appleid.apple.com (`response_mode=form_post`): the session cookie (SameSite=Lax)
 * is not sent on that cross-site POST. `handoff()` answers it outside the web group (no session, no CSRF), keeps the
 * posted fields in the cache for a moment, and sends the browser on to the same-site GET callback, where the session
 * is back and `state` is checked.
 */
class SocialLoginController extends Controller
{
    /** Something went wrong with the provider (or the user came back with an expired or forged state). */
    public const string FAILED = 'failed';

    /** The user cancelled at the provider. */
    public const string CANCELLED = 'cancelled';

    /** A re-authentication came back as another identity than one linked to the signed-in account. */
    public const string WRONG_ACCOUNT = 'wrong_account';

    /** How long the fields Apple posted wait for the browser's GET. */
    private const int HANDOFF_TTL = 300;

    /** The longest field kept from a callback: a code, a state or Apple's `user` JSON are far shorter. */
    private const int MAX_FIELD_LENGTH = 4096;

    public function redirect(Request $request, string $provider, SocialLoginClient $client): RedirectResponse
    {
        $provider = NativeProvider::from($provider);
        $user = $request->user();
        $confirm = $request->boolean('confirm') && $user !== null;

        if ($user !== null && ! $confirm) {
            return redirect()->intended(Fortify::redirects('login'));
        }

        $state = Str::random(40);
        $nonce = Str::random(40);

        $request->session()->put(self::sessionKey($provider), [
            'state' => $state,
            'nonce' => $nonce,
            'intent' => $confirm ? 'confirm' : 'login',
        ]);

        if ($confirm) {
            $request->session()->put('url.intended', IdentityProviderLogin::confirmTarget($request));
        }

        try {
            return redirect()->away($client->authorizationUrl($provider, $state, $nonce, chooseAccount: $confirm));
        } catch (Throwable $e) {
            report($e);

            return $this->refused($provider, $confirm, self::FAILED);
        }
    }

    /**
     * Apple's `form_post`, outside the web group. The fields wait in the cache under a random key, which only the
     * browser that posted them learns; the GET callback still checks `state` against that browser's session.
     */
    public function handoff(Request $request): RedirectResponse
    {
        $key = Str::random(40);

        Cache::put(self::handoffKey($key), self::stringFields($request->only(['state', 'code', 'user', 'error'])), self::HANDOFF_TTL);

        return redirect()->to(route('social.callback', ['provider' => NativeProvider::Apple->value, 'handoff' => $key]), 303);
    }

    public function callback(
        Request $request,
        string $provider,
        SocialLoginClient $client,
        VerifyIdToken $verify,
        ResolveNativeUser $resolve,
    ): RedirectResponse {
        $provider = NativeProvider::from($provider);
        $pending = $request->session()->pull(self::sessionKey($provider));
        $pending = is_array($pending) ? $pending : [];
        $confirm = ($pending['intent'] ?? null) === 'confirm' && $request->user() !== null;

        // Only a re-authentication may come back signed in: never switch a signed-in browser to another account.
        if (! $confirm && $request->user() !== null) {
            return redirect()->intended(Fortify::redirects('login'));
        }

        $fields = $this->fields($request, $provider);

        if (isset($fields['error'])) {
            // Google: `access_denied`; Apple: `user_cancelled_authorize`.
            return $this->refused($provider, $confirm, in_array($fields['error'], ['access_denied', 'user_cancelled_authorize'], true)
                ? self::CANCELLED
                : self::FAILED);
        }

        $state = $pending['state'] ?? null;
        $nonce = $pending['nonce'] ?? null;

        if (! is_string($state) || ! is_string($nonce) || ! isset($fields['state'], $fields['code'])
            || ! hash_equals($state, $fields['state'])) {
            return $this->refused($provider, $confirm, self::FAILED);
        }

        try {
            $identity = $verify($provider, $client->idToken($provider, $fields['code']), $nonce, [SocialLogin::clientId($provider)]);
        } catch (Throwable $e) {
            // A token we refuse (`NativeSignInRefused`) is expected; anything else (the provider, the key) is logged.
            if (! $e instanceof NativeSignInRefused) {
                report($e);
            }

            return $this->refused($provider, $confirm, self::FAILED);
        }

        if ($confirm) {
            return $this->confirm($request, $provider, $identity);
        }

        try {
            $user = $resolve($identity, self::appleName($fields['user'] ?? null), allowTwoFactor: true);
        } catch (NativeSignInRefused $e) {
            return $this->refused($provider, false, $e->reason);
        }

        return IdentityProviderLogin::complete($request, $user);
    }

    /**
     * The provider re-authenticated the signed-in account: it counts as confirming the password. Neither Google nor
     * Apple can be asked to log the user in again (no `prompt=login`, no `auth_time` from Apple), so the proof is a
     * fresh round trip through the provider for an identity linked to this account. That is why only password-less
     * accounts are offered it (`SocialLogin::confirmProviders`): an account with a password types it.
     */
    private function confirm(Request $request, NativeProvider $provider, NativeIdentity $identity): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $linked = $user->socialAccounts()
            ->where('provider', $provider)
            ->where('subject', $identity->subject)
            ->exists();

        if (! $linked) {
            return $this->refused($provider, true, self::WRONG_ACCOUNT);
        }

        // Offered only to password-less accounts; one with a password confirms with it.
        if ($user->hasPassword()) {
            return $this->refused($provider, true, self::FAILED);
        }

        return IdentityProviderLogin::confirmed($request);
    }

    /**
     * Google answers in the query string; Apple's posted fields come through `handoff()`, once.
     *
     * @return array<string, string>
     */
    private function fields(Request $request, NativeProvider $provider): array
    {
        if ($provider === NativeProvider::Apple) {
            $key = $request->query('handoff');
            $fields = is_string($key) && $key !== '' ? Cache::pull(self::handoffKey($key)) : null;

            return is_array($fields) ? self::stringFields($fields) : [];
        }

        return self::stringFields($request->only(['state', 'code', 'error']));
    }

    /**
     * The fields that are strings of a sane length; anything else is dropped (and so fails the state check).
     *
     * @param  array<mixed>  $fields
     * @return array<string, string>
     */
    private static function stringFields(array $fields): array
    {
        return array_filter(
            $fields,
            fn (mixed $value, int|string $key) => is_string($key) && is_string($value) && strlen($value) <= self::MAX_FIELD_LENGTH,
            ARRAY_FILTER_USE_BOTH,
        );
    }

    /**
     * Apple sends the name only on the first authorization, as JSON in the `user` field:
     * `{"name": {"firstName": "Ada", "lastName": "Lovelace"}, "email": "…"}`.
     */
    private static function appleName(?string $user): ?string
    {
        $data = is_string($user) ? json_decode($user, true) : null;
        $name = is_array($data) && is_array($data['name'] ?? null) ? $data['name'] : [];
        $parts = array_filter([$name['firstName'] ?? null, $name['lastName'] ?? null], fn (mixed $part) => is_string($part) && trim($part) !== '');
        $full = trim(implode(' ', array_map('trim', $parts)));

        return $full !== '' ? $full : null;
    }

    private static function sessionKey(NativeProvider $provider): string
    {
        return "social_login.{$provider->value}";
    }

    private static function handoffKey(string $key): string
    {
        return 'social-login.apple-handoff.'.hash('sha256', $key);
    }

    private function refused(NativeProvider $provider, bool $confirm, string $reason): RedirectResponse
    {
        return redirect()->route($confirm ? 'password.confirm' : 'login')
            ->with('socialError', ['provider' => $provider->value, 'reason' => $reason]);
    }
}
