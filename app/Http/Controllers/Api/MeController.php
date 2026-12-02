<?php

namespace App\Http\Controllers\Api;

use App\Actions\Account\DeleteAccount;
use App\Billing\GooglePlay\GooglePlayUnavailable;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Passport\AccessToken;
use Laravel\Passport\Client;
use Laravel\Passport\Passport;
use Throwable;

class MeController extends Controller
{
    /**
     * The token's account and its entitlement, so an app can show the paywall before syncing. Same shape as the web's
     * shared `auth.user` and `account` props, plus `account.free`: the weekly limit of a free account (SaaS mode, no
     * plan), null otherwise.
     */
    public function show(Request $request): JsonResponse
    {
        /** @var User $user */
        $user = $request->user();

        return response()->json([
            'user' => $user,
            'account' => $user->accountSummary(),
        ]);
    }

    /**
     * Deletes the account, as Settings › Profile does (App Store guideline 5.1.1(v)). Only with a token a native app
     * got: AI agents (personal access tokens, MCP connectors) may read and write tasks, but can't delete the account.
     * When a store subscription can't be cancelled the account is kept and the answer is `503` with
     * `code: store_unavailable` (Google Play could not be reached); any other failure is `503` without a `code`.
     */
    public function destroy(Request $request, DeleteAccount $deleteAccount): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->token();
        $client = $token instanceof AccessToken ? Passport::client()->newQuery()->find($token->oauth_client_id) : null;

        if (! $client instanceof Client || ! self::isNativeApp($client)) {
            return response()->json([
                'error' => 'forbidden',
                'error_description' => 'Only a token from a signed-in app can delete the account.',
            ], 403);
        }

        try {
            $deleteAccount($user);
        } catch (GooglePlayUnavailable $e) {
            report($e);

            return response()->json([
                'error' => 'temporarily_unavailable',
                'error_description' => 'Your Google Play subscription could not be cancelled right now, so the account was not deleted. Please try again later, or cancel the subscription in Google Play first.',
                'code' => 'store_unavailable',
                'message' => __('Your Google Play subscription could not be cancelled right now, so your account was not deleted. Please try again later, or cancel the subscription in Google Play first.'),
            ], 503);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'error' => 'temporarily_unavailable',
                'error_description' => 'The account could not be deleted right now. Please try again.',
            ], 503);
        }

        return response()->noContent();
    }

    /**
     * A public client that redirects to an app's own scheme (`plainweek://`, `config/mcp.php` `custom_schemes`): the
     * native apps. Agents register loopback or https redirects, and the consent card shows the scheme to the user.
     */
    private static function isNativeApp(Client $client): bool
    {
        if ($client->confidential() || $client->hasGrantType('personal_access')) {
            return false;
        }

        $schemes = (array) config('mcp.custom_schemes', []);

        foreach ((array) $client->getAttribute('redirect_uris') as $uri) {
            if (in_array(strtolower((string) parse_url((string) $uri, PHP_URL_SCHEME)), $schemes, true)) {
                return true;
            }
        }

        return false;
    }
}
