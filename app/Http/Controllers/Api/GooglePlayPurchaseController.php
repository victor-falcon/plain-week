<?php

namespace App\Http\Controllers\Api;

use App\Billing\GooglePlay\GooglePlayConfig;
use App\Billing\GooglePlay\GooglePlayPurchases;
use App\Billing\GooglePlay\GooglePlayUnavailable;
use App\Billing\GooglePlay\PurchaseBelongsToAnotherAccount;
use App\Billing\GooglePlay\PurchaseNotFound;
use App\Billing\Plan;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class GooglePlayPurchaseController extends Controller
{
    /**
     * The Android app reports a purchase (after buying or restoring): the server verifies it with Google Play, stores
     * it and answers the purchase and the account, like `GET /api/v1/me`.
     */
    public function store(Request $request, GooglePlayPurchases $purchases): JsonResponse
    {
        $validated = $request->validate([
            'product_id' => ['required', 'string', Rule::in(array_map(fn (Plan $plan) => $plan->storeProductId(), Plan::cases()))],
            'purchase_token' => ['required', 'string', 'max:512'],
        ]);

        abort_unless(GooglePlayConfig::configured(), 503, __('Google Play purchases are not set up on this server.'));

        /** @var User $user */
        $user = $request->user();

        try {
            $purchase = $purchases->verify($user, $validated['product_id'], $validated['purchase_token']);
        } catch (PurchaseNotFound) {
            throw ValidationException::withMessages(['purchase_token' => __('Google Play does not know this purchase.')]);
        } catch (PurchaseBelongsToAnotherAccount) {
            return response()->json(['message' => __('This purchase is already linked to another account.')], 409);
        } catch (GooglePlayUnavailable $e) {
            report($e);

            abort(503, __('Could not check the purchase with Google Play. Please try again.'));
        }

        return response()->json([
            'purchase' => [
                'productId' => $purchase->product_id,
                'state' => $purchase->state->value,
                'expiresAt' => $purchase->expires_at?->toIso8601ZuluString(),
            ],
            'account' => $user->appAccountSummary(),
        ]);
    }
}
