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

class GooglePlayPurchaseController extends Controller
{
    /**
     * The Android app reports a purchase (after buying or restoring): the server verifies it with Google Play, stores
     * it and answers the purchase and the account, like `GET /api/v1/me`. Failures carry a stable `code` the app maps:
     * `purchase_not_found` (422), `purchase_owned_by_another_account` (409), `store_not_configured` and
     * `store_unavailable` (503, retry later).
     */
    public function store(Request $request, GooglePlayPurchases $purchases): JsonResponse
    {
        if (! GooglePlayConfig::configured()) {
            return $this->error(503, 'store_not_configured', __('Google Play purchases are not set up on this server.'));
        }

        $validated = $request->validate([
            'product_id' => ['required', 'string', Rule::in(array_map(fn (Plan $plan) => $plan->storeProductId(), Plan::cases()))],
            'purchase_token' => ['required', 'string', 'max:512'],
        ]);

        /** @var User $user */
        $user = $request->user();

        try {
            $purchase = $purchases->verify($user, $validated['product_id'], $validated['purchase_token']);
        } catch (PurchaseNotFound) {
            $message = __('Google Play does not know this purchase.');

            return $this->error(422, 'purchase_not_found', $message, ['errors' => ['purchase_token' => [$message]]]);
        } catch (PurchaseBelongsToAnotherAccount) {
            return $this->error(409, 'purchase_owned_by_another_account', __('This purchase is already linked to another account.'));
        } catch (GooglePlayUnavailable $e) {
            report($e);

            return $this->error(503, 'store_unavailable', __('Could not check the purchase with Google Play. Please try again.'));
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

    /**
     * @param  array<string, mixed>  $extra
     */
    private function error(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code, ...$extra], $status);
    }
}
