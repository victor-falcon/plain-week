<?php

namespace App\Http\Controllers\Billing;

use App\Billing\GooglePlay\GooglePlayConfig;
use App\Billing\GooglePlay\GooglePlayPurchases;
use App\Billing\GooglePlay\GooglePlayUnavailable;
use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;

/**
 * Google Play real-time developer notifications, pushed by a Cloud Pub/Sub push subscription to
 * `/google-play/rtdn?token=<GOOGLE_PLAY_RTDN_TOKEN>`. Each one names a purchase: a stored one is verified again with
 * Google (or revoked, for a voided purchase). Any 2xx acknowledges the message; a 503 makes Pub/Sub retry it.
 */
class GooglePlayNotificationController extends Controller
{
    public function __invoke(Request $request, GooglePlayPurchases $purchases): Response
    {
        $secret = GooglePlayConfig::rtdnToken();

        // Without a secret anyone could make the server ask Google about tokens.
        abort_if($secret === null, 503, 'GOOGLE_PLAY_RTDN_TOKEN is not set.');
        abort_unless(hash_equals($secret, (string) $request->query('token')), 403);

        $data = $request->input('message.data');
        $notification = is_string($data) ? json_decode((string) base64_decode($data, true), true) : null;

        // A malformed message would fail the same way on every retry: acknowledge it.
        if (! is_array($notification)) {
            Log::warning('Google Play notification without a readable payload.', ['messageId' => $request->input('message.messageId')]);

            return response()->noContent();
        }

        if (($notification['packageName'] ?? null) !== GooglePlayConfig::packageName()) {
            return response()->noContent();
        }

        $token = $notification['subscriptionNotification']['purchaseToken']
            ?? $notification['oneTimeProductNotification']['purchaseToken']
            ?? $notification['voidedPurchaseNotification']['purchaseToken']
            ?? null;

        // A test notification, or a purchase the app has not reported yet: it is verified when the app does.
        $purchase = is_string($token) ? $purchases->find($token) : null;

        if ($purchase === null) {
            return response()->noContent();
        }

        if (isset($notification['voidedPurchaseNotification'])) {
            $purchases->revoke($purchase);

            return response()->noContent();
        }

        try {
            $purchases->refresh($purchase);
        } catch (GooglePlayUnavailable $e) {
            report($e);

            abort(503);
        }

        return response()->noContent();
    }
}
