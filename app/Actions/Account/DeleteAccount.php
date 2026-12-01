<?php

namespace App\Actions\Account;

use App\Integrations\GoogleCalendar\DisconnectGoogleCalendar;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Passport\Passport;
use Stripe\Exception\InvalidRequestException;
use Throwable;

/**
 * Deletes an account and everything it owns (Settings › Profile and `DELETE /api/v1/me`). The rows go with the user
 * through their foreign keys; what lives elsewhere is cleaned up first:
 *
 * - A running Stripe subscription (SaaS mode) is cancelled at once, or the customer would keep being charged. If
 *   Stripe can't be reached the account is not deleted, so the user can try again; one Stripe no longer has counts
 *   as cancelled. A Stripe call can't be rolled back: if the database then failed, the account stays without it.
 * - The Google Calendar connection is removed, best effort: the account is deleted whatever Google answers.
 * - App and agent tokens and pending authorization codes are deleted explicitly, not left to the cascade.
 */
final class DeleteAccount
{
    public function __construct(private readonly DisconnectGoogleCalendar $disconnectGoogleCalendar) {}

    /**
     * @throws Throwable when the Stripe subscription could not be cancelled; nothing was deleted then.
     */
    public function __invoke(User $user): void
    {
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
