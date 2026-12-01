<?php

namespace App\Auth\Native;

use App\Models\User;
use DateInterval;
use Laravel\Mcp\Server\Registrar;
use Laravel\Passport\Passport;
use League\OAuth2\Server\Entities\ClientEntityInterface;
use League\OAuth2\Server\Exception\OAuthServerException;
use League\OAuth2\Server\Grant\AbstractGrant;
use League\OAuth2\Server\Repositories\RefreshTokenRepositoryInterface;
use League\OAuth2\Server\RequestAccessTokenEvent;
use League\OAuth2\Server\RequestEvent;
use League\OAuth2\Server\RequestRefreshTokenEvent;
use League\OAuth2\Server\ResponseTypes\ResponseTypeInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Issues an access and a refresh token to the app's public OAuth client for `$user`, whom the native sign-in already
 * verified. Never registered on Passport's server (`/oauth/token` doesn't know it): `NativeSignInController` enables
 * it on a copy, for one request, once the user is known. The tokens are those of the authorization code grant (same
 * lifetimes, scope `mcp:use`), so the app refreshes them at `/oauth/token` like any other.
 */
final class NativeSignInGrant extends AbstractGrant
{
    public const string IDENTIFIER = 'urn:plainweek:native-sign-in';

    public function __construct(private readonly User $user, RefreshTokenRepositoryInterface $refreshTokenRepository)
    {
        $this->setRefreshTokenRepository($refreshTokenRepository);
        $this->setRefreshTokenTTL(Passport::refreshTokensExpireIn());
    }

    public function getIdentifier(): string
    {
        return self::IDENTIFIER;
    }

    public function respondToAccessTokenRequest(
        ServerRequestInterface $request,
        ResponseTypeInterface $responseType,
        DateInterval $accessTokenTTL,
    ): ResponseTypeInterface {
        $client = $this->validateClient($request);

        if ($client->isConfidential()) {
            throw OAuthServerException::invalidClient($request);
        }

        $userId = (string) $this->user->getAuthIdentifier();
        $scopes = $this->scopeRepository->finalizeScopes(
            $this->validateScopes(Registrar::OAUTH_SCOPE), $this->getIdentifier(), $client, $userId,
        );

        $accessToken = $this->issueAccessToken($accessTokenTTL, $client, $userId, $scopes);
        $this->getEmitter()->emit(new RequestAccessTokenEvent(RequestEvent::ACCESS_TOKEN_ISSUED, $request, $accessToken));
        $responseType->setAccessToken($accessToken);

        $refreshToken = $this->issueRefreshToken($accessToken);

        if ($refreshToken !== null) {
            $this->getEmitter()->emit(new RequestRefreshTokenEvent(RequestEvent::REFRESH_TOKEN_ISSUED, $request, $refreshToken));
            $responseType->setRefreshToken($refreshToken);
        }

        return $responseType;
    }

    /**
     * A client may sign in natively when it may use the authorization code grant: the client the app registered.
     * Passport checks a client's `grant_types` against the grant's identifier, which no registered client lists.
     */
    protected function supportsGrantType(ClientEntityInterface $client, string $grantType): bool
    {
        return parent::supportsGrantType($client, $grantType === self::IDENTIFIER ? 'authorization_code' : $grantType);
    }
}
