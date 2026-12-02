<?php

namespace App\Http\Controllers\Settings;

use App\Actions\Account\DeleteAccount;
use App\Auth\PasswordConfirmation;
use App\Auth\Social\SocialLogin;
use App\Billing\GooglePlay\GooglePlayUnavailable;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            // A password-less account deletes itself without a password field, once it confirmed at the IdP.
            'passwordConfirmed' => PasswordConfirmation::recent($request),
            // Where a password-less account linked to Google or Apple re-authenticates before deleting itself.
            'socialConfirmProviders' => SocialLogin::confirmProviders($request->user()),
            // The delete dialog says a Play subscription will be cancelled and an App Store one must be cancelled at Apple.
            'storeSubscriptions' => DeleteAccount::renewingStoreSubscriptions($request->user()),
        ]);
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        $request->user()->fill($request->validated());

        if ($request->user()->isDirty('email')) {
            $request->user()->email_verified_at = null;
        }

        $request->user()->save();

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request, DeleteAccount $deleteAccount): RedirectResponse
    {
        try {
            $deleteAccount($request->user());
        } catch (GooglePlayUnavailable $e) {
            report($e);

            Inertia::flash('toast', ['type' => 'error', 'message' => __('Your Google Play subscription could not be cancelled right now, so your account was not deleted. Please try again later, or cancel the subscription in Google Play first.')]);

            return to_route('profile.edit');
        } catch (Throwable $e) {
            report($e);

            Inertia::flash('toast', ['type' => 'error', 'message' => __('Your account could not be deleted right now. Please try again.')]);

            return to_route('profile.edit');
        }

        // Not logout(): it would save a new remember token, inserting the deleted user again.
        Auth::logoutCurrentDevice();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
