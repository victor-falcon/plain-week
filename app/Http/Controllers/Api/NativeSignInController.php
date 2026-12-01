<?php

namespace App\Http\Controllers\Api;

use App\Auth\Native\NativeProvider;
use App\Auth\Native\NativeSignInGrant;
use App\Auth\Native\NativeSignInRefused;
use App\Auth\Native\ResolveNativeUser;
use App\Auth\Native\VerifyIdToken;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Laravel\Passport\Bridge\RefreshTokenRepository;
use Laravel\Passport\ClientRepository;
use Laravel\Passport\Http\Controllers\ConvertsPsrResponses;
use Laravel\Passport\Http\Controllers\HandlesOAuthErrors;
use Laravel\Passport\Passport;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * Sign in with Apple and Google from the native apps: the app sends the ID token its platform SDK returned and gets
 * the same tokens `/oauth/token` gives after the browser flow. See docs/architecture.md, "Native sign-in".
 */
class NativeSignInController extends Controller
{
    use ConvertsPsrResponses, HandlesOAuthErrors;

    /**
     * Which providers are on, so the app shows only their buttons.
     */
    public function providers(): JsonResponse
    {
        return response()->json(['providers' => NativeProvider::availability()]);
    }

    public function store(
        Request $request,
        VerifyIdToken $verify,
        ResolveNativeUser $resolve,
        ClientRepository $clients,
        AuthorizationServer $server,
        ServerRequestInterface $psrRequest,
        ResponseInterface $psrResponse,
    ): Response {
        $data = $request->validate([
            'provider' => ['required', 'string', Rule::enum(NativeProvider::class)],
            'id_token' => ['required', 'string', 'max:8192'],
            'client_id' => ['required', 'string', 'max:255'],
            'name' => ['nullable', 'string', 'max:255'],
            'nonce' => ['nullable', 'string', 'max:255'],
        ]);

        $provider = NativeProvider::from($data['provider']);

        if (! $provider->enabled()) {
            return $this->error(404, 'provider_disabled', "Sign in with {$provider->value} is not available on this instance.");
        }

        // Before the token is even looked at: no account is created or linked for an app we don't know.
        $client = $clients->findActive($data['client_id']);

        if ($client === null || $client->confidential() || ! $client->hasGrantType('authorization_code')) {
            return $this->error(401, 'invalid_client', 'Unknown client: register the app at /oauth/register first.');
        }

        try {
            $user = $resolve($verify($provider, $data['id_token'], $data['nonce'] ?? null), $data['name'] ?? null);

            if ($user->two_factor_secret !== null && $user->two_factor_confirmed_at !== null) {
                throw new NativeSignInRefused(NativeSignInRefused::TWO_FACTOR_REQUIRED);
            }
        } catch (NativeSignInRefused $e) {
            return $this->error($e->status(), $e->reason, $e->getMessage());
        }

        // A copy of Passport's server with the grant for this user only; /oauth/token never offers it.
        $server = clone $server;
        $server->enableGrantType(
            new NativeSignInGrant($user, app(RefreshTokenRepository::class)),
            Passport::tokensExpireIn(),
        );

        return $this->withErrorHandling(fn () => $this->convertResponse($server->respondToAccessTokenRequest(
            $psrRequest->withParsedBody(['grant_type' => NativeSignInGrant::IDENTIFIER, 'client_id' => (string) $client->getKey()]),
            $psrResponse,
        )));
    }

    private function error(int $status, string $error, string $description): JsonResponse
    {
        return response()->json(['error' => $error, 'error_description' => $description], $status);
    }
}
