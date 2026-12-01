<?php

namespace App\Http\Controllers\Billing;

use App\Billing\AppStore\AppStorePayloads;
use App\Billing\AppStore\AppStorePurchases;
use App\Billing\AppStore\InvalidSignedPayload;
use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * App Store Server Notifications v2 (`POST /webhooks/app-store`): renewals, expirations, refunds and revocations of
 * purchases linked to accounts. No auth: the signed payload is verified like a transaction from the app. A `2xx`
 * tells Apple to stop retrying, so only a payload that does not verify gets a `400`. See docs/saas.md, "App Store".
 */
class AppStoreWebhookController extends Controller
{
    public function __invoke(Request $request, AppStorePayloads $payloads, AppStorePurchases $purchases): JsonResponse|Response
    {
        $signedPayload = $request->input('signedPayload');

        if (! is_string($signedPayload) || strlen($signedPayload) > 65536) {
            return response()->json(['error' => 'invalid_payload'], 400);
        }

        try {
            $notification = $payloads->notification($signedPayload);
        } catch (InvalidSignedPayload $e) {
            // Logged, not reported: anyone can post here.
            Log::warning('Refused an App Store notification: '.$e->getMessage());

            return response()->json(['error' => 'invalid_payload'], 400);
        }

        $purchases->apply($notification);

        return response()->noContent();
    }
}
