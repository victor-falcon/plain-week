<?php

namespace App\Http\Controllers\Api;

use App\Billing\AppStore\AppStorePayloads;
use App\Billing\AppStore\AppStorePurchases;
use App\Billing\AppStore\InvalidSignedPayload;
use App\Billing\AppStore\TransactionOwnedByAnotherAccount;
use App\Http\Controllers\Controller;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AppStorePurchaseController extends Controller
{
    /**
     * The iOS app reports its StoreKit 2 transactions (`Transaction.jwsRepresentation`) after buying, at launch or on a
     * restore: each one is verified offline and linked to the account, and the answer has the purchases and the
     * account, like `GET /api/v1/me`. Failures carry a stable `code` the app maps: `invalid_transaction` (422) and
     * `purchase_owned_by_another_account` (409).
     */
    public function store(Request $request, AppStorePayloads $payloads, AppStorePurchases $purchases): JsonResponse
    {
        $validated = $request->validate([
            'signed_transaction' => ['required_without:signed_transactions', 'string', 'max:16384'],
            'signed_transactions' => ['required_without:signed_transaction', 'array', 'min:1', 'max:50'],
            'signed_transactions.*' => ['string', 'max:16384'],
        ]);

        /** @var list<string> $signed */
        $signed = isset($validated['signed_transaction']) ? [$validated['signed_transaction']] : array_values($validated['signed_transactions']);

        /** @var User $user */
        $user = $request->user();

        try {
            $stored = $purchases->claim($user, array_map($payloads->transaction(...), $signed));
        } catch (InvalidSignedPayload $e) {
            $message = __('The App Store transaction could not be verified.');

            return $this->error(422, 'invalid_transaction', $message, ['reason' => $e->getMessage()]);
        } catch (TransactionOwnedByAnotherAccount) {
            return $this->error(409, 'purchase_owned_by_another_account', __('This purchase is already linked to another account.'));
        }

        return response()->json([
            'purchases' => array_map(fn (StorePurchase $purchase) => [
                'productId' => $purchase->product_id,
                'state' => $purchase->state->value,
                'expiresAt' => $purchase->expires_at?->toIso8601ZuluString(),
            ], $stored),
            'account' => $user->appAccountSummary(),
        ]);
    }

    /**
     * Same shape as the Google Play purchase endpoint's errors.
     *
     * @param  array<string, mixed>  $extra
     */
    private function error(int $status, string $code, string $message, array $extra = []): JsonResponse
    {
        return response()->json(['message' => $message, 'code' => $code, ...$extra], $status);
    }
}
