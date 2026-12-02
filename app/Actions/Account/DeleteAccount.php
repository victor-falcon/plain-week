<?php

namespace App\Actions\Account;

use App\Billing\GooglePlay\GooglePlayApi;
use App\Billing\GooglePlay\GooglePlayConfig;
use App\Billing\GooglePlay\GooglePlayUnavailable;
use App\Billing\GooglePlay\VerifiedPurchase;
use App\Billing\Store;
use App\Integrations\GoogleCalendar\DisconnectGoogleCalendar;
use App\Models\StorePurchase;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Stripe\Exception\InvalidRequestException;
use Throwable;

/**
 * Deletes an account and everything it owns (Settings › Profile and `DELETE /api/v1/me`). The rows go with the user
 * through their foreign keys; what lives elsewhere is cleaned up first:
 *
 * - Every Google Play subscription of the account that still renews stops renewing (`subscriptionsv2.cancel`, no
 *   refund: the paid period runs out). If Google can't be reached the account is not deleted, so the user can try
 *   again (`GooglePlayUnavailable`); one Google no longer knows, or no longer renews, needs nothing. On an instance
 *   without a Play service account nothing can be cancelled: that is reported and the account deleted.
 * - A running Stripe subscription (SaaS mode) is cancelled at once, or the customer would keep being charged. If
 *   Stripe can't be reached the account is not deleted, so the user can try again; one Stripe no longer has counts
 *   as cancelled.
 * - The Google Calendar connection is removed, best effort: the account is deleted whatever Google answers.
 * - App and agent tokens and pending authorization codes are deleted explicitly, not left to the cascade.
 *
 * App Store subscriptions can't be cancelled by a server: the delete dialog tells the user to cancel them in their
 * Apple account settings. Lifetime purchases need nothing. A store or Stripe call can't be rolled back: if a later
 * step fails, the account stays with what was already cancelled.
 */
final class DeleteAccount
{
    public function __construct(
        private readonly DisconnectGoogleCalendar $disconnectGoogleCalendar,
        private readonly GooglePlayApi $googlePlay,
    ) {}

    /**
     * The account's store subscriptions that still renew, by store: what deleting it would cancel (Google Play) or
     * leave running (App Store).
     *
     * @return array{googlePlay: bool, appStore: bool}
     */
    public static function renewingStoreSubscriptions(User $user): array
    {
        $renewing = self::renewing($user);

        return [
            'googlePlay' => $renewing->contains('store', Store::GooglePlay),
            'appStore' => $renewing->contains('store', Store::AppStore),
        ];
    }

    /**
     * @throws GooglePlayUnavailable when a Google Play subscription could not be cancelled; nothing was deleted then.
     * @throws Throwable when the Stripe subscription could not be cancelled; the account was not deleted then.
     */
    public function __invoke(User $user): void
    {
        $this->cancelGooglePlaySubscriptions($user);
        $this->cancelSubscription($user);

        if ($user->googleCalendarConnection !== null) {
            try {
                ($this->disconnectGoogleCalendar)($user->googleCalendarConnection);
            } catch (Throwable $e) {
                report($e);
            }
        }

        DB::transaction(function () use ($user): void {
            Passport::token()->newQuery()->where('user_id', $user->getKey())->delete();
            Passport::authCode()->newQuery()->where('user_id', $user->getKey())->delete();

            $user->delete();
        });
    }

    /**
     * @return Collection<int, StorePurchase>
     */
    private static function renewing(User $user): Collection
    {
        return $user->storePurchases()->get()
            ->filter(fn (StorePurchase $purchase) => $purchase->plan()?->isSubscription() === true && $purchase->state->renews())
            ->values();
    }

    /**
     * Google is asked first where each subscription stands: a stored state may lag behind (a missed notification),
     * and one that already stopped renewing, or that Google forgot, needs no cancel.
     */
    private function cancelGooglePlaySubscriptions(User $user): void
    {
        $subscriptions = self::renewing($user)->where('store', Store::GooglePlay);

        if ($subscriptions->isEmpty()) {
            return;
        }

        if (! GooglePlayConfig::configured()) {
            report(new GooglePlayUnavailable("Google Play is not configured: the Play subscriptions of account #{$user->id} were not cancelled before deleting it."));

            return;
        }

        foreach ($subscriptions as $subscription) {
            $answer = $this->googlePlay->subscription($subscription->purchase_token);

            if ($answer === null) {
                // Counts as cancelled. Google keeps a subscription well past its end, so one still paid for may point
                // to a wrong package or key instead: reported, never blocking.
                if ($subscription->expires_at?->isFuture() === true) {
                    report(new GooglePlayUnavailable("Google Play does not know the running purchase #{$subscription->id} of account #{$user->id}; deleting it anyway."));
                }

                continue;
            }

            if (VerifiedPurchase::fromSubscription($answer)->state->renews()) {
                $this->googlePlay->cancelSubscription($subscription->purchase_token);
            }
        }
    }

    private function cancelSubscription(User $user): void
    {
        if (! config('saas.enabled') || $user->stripe_id === null) {
            return;
        }

        $subscription = $user->subscription('default');

        // Already cancelled (ends at the period's end, or ended): Stripe charges nothing more.
        if ($subscription === null || $subscription->canceled() || $subscription->stripe_status === 'incomplete_expired') {
            return;
        }

        try {
            $subscription->cancelNow();
        } catch (InvalidRequestException $e) {
            // Already gone at Stripe (deleted by hand, or the customer was): nothing left to charge.
            if ($e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }

            $subscription->markAsCanceled();
        }
    }
}
