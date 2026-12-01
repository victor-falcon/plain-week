<?php

namespace App\Http\Controllers\Api;

use App\Actions\Account\DeleteAccount;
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
     * shared `auth.user` and `account` props.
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
     * Deletes the account, as Settings › Profile does (App Store guideline 5.1.1(v)). Only with a token an OAuth app
     * got (the native apps): a personal access token, handed to an agent, can't delete the account it reads.
     */
    public function destroy(Request $request, DeleteAccount $deleteAccount): JsonResponse|Response
    {
        /** @var User $user */
        $user = $request->user();
        $token = $user->token();
        $client = $token instanceof AccessToken ? Passport::client()->newQuery()->find($token->oauth_client_id) : null;

        if (! $client instanceof Client || $client->hasGrantType('personal_access')) {
            return response()->json([
                'error' => 'forbidden',
                'error_description' => 'Only a token from a signed-in app can delete the account.',
            ], 403);
        }

        try {
            $deleteAccount($user);
        } catch (Throwable $e) {
            report($e);

            return response()->json([
                'error' => 'temporarily_unavailable',
                'error_description' => 'The account could not be deleted right now. Please try again.',
            ], 503);
        }

        return response()->noContent();
    }
}
