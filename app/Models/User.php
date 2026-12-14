<?php

namespace App\Models;

use App\Billing\FreeTier;
use App\Billing\Plan;
use App\Billing\StripeCatalog;
use App\Enums\ReferralSource;
use App\Support\Translations;
use Database\Factories\UserFactory;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Contracts\Translation\HasLocalePreference;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Carbon;
use Laravel\Cashier\Billable;
use Laravel\Fortify\Contracts\PasskeyUser;
use Laravel\Fortify\PasskeyAuthenticatable;
use Laravel\Fortify\TwoFactorAuthenticatable;
use Laravel\Passport\Contracts\OAuthenticatable;
use Laravel\Passport\HasApiTokens;

/**
 * @property int $id
 * @property string $name
 * @property string $email
 * @property Carbon|null $email_verified_at
 * @property string|null $password
 * @property string|null $two_factor_secret
 * @property string|null $two_factor_recovery_codes
 * @property Carbon|null $two_factor_confirmed_at
 * @property string|null $remember_token
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property string|null $stripe_id
 * @property Carbon|null $lifetime_purchased_at
 * @property string|null $lifetime_payment_id
 * @property Carbon|null $lifetime_offer_seen_at
 * @property string|null $timezone
 * @property string $notification_morning_time
 * @property ReferralSource|null $referral_source
 * @property string|null $locale
 * @property string|null $language
 * @property Carbon|null $welcomed_at
 * @property string|null $oidc_issuer
 * @property string|null $oidc_sub
 */
#[Fillable(['name', 'email', 'password', 'referral_source', 'locale'])]
#[Hidden(['storePurchases', 'password', 'oidc_issuer', 'oidc_sub', 'two_factor_secret', 'two_factor_recovery_codes', 'remember_token', 'stripe_id', 'pm_type', 'pm_last_four', 'lifetime_payment_id'])]
class User extends Authenticatable implements HasLocalePreference, MustVerifyEmail, OAuthenticatable, PasskeyUser
{
    /** @use HasFactory<UserFactory> */
    use Billable, HasApiTokens, HasFactory, Notifiable, PasskeyAuthenticatable, TwoFactorAuthenticatable;

    /**
     * The column defaults, so a new model has them before it is reloaded.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'notification_morning_time' => '08:00',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'two_factor_confirmed_at' => 'datetime',
            'lifetime_purchased_at' => 'datetime',
            'lifetime_offer_seen_at' => 'datetime',
            'welcomed_at' => 'datetime',
            'referral_source' => ReferralSource::class,
        ];
    }

    /**
     * The language picked in Settings › Preferences, when the instance still offers it. Mail and notifications use
     * it; null ("Browser default") leaves the request's language, or APP_LOCALE outside a request.
     */
    public function preferredLocale(): ?string
    {
        return app(Translations::class)->isAvailable($this->language) ? $this->language : null;
    }

    /**
     * False for an account created through single sign-on that never set a password: it can't log in with one, and
     * confirms sensitive actions at the IdP instead.
     */
    public function hasPassword(): bool
    {
        return $this->password !== null;
    }

    /**
     * An empty string for an account without a password (single sign-on, Google, Apple). The session guard refuses a
     * "remember me" cookie when this isn't a string, so a null here signed those accounts out once their session
     * expired. An empty hash never matches a password: hashers and `current_password` reject it.
     */
    public function getAuthPassword(): string
    {
        return $this->password ?? '';
    }

    /**
     * @return HasMany<Task, $this>
     */
    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class);
    }

    /**
     * @return HasMany<TaskLabel, $this>
     */
    public function taskLabels(): HasMany
    {
        return $this->hasMany(TaskLabel::class);
    }

    /**
     * @return HasMany<McpActivity, $this>
     */
    public function mcpActivities(): HasMany
    {
        return $this->hasMany(McpActivity::class);
    }

    /**
     * @return HasMany<PushSubscription, $this>
     */
    public function pushSubscriptions(): HasMany
    {
        return $this->hasMany(PushSubscription::class);
    }

    /**
     * @return HasMany<StorePurchase, $this>
     */
    public function storePurchases(): HasMany
    {
        return $this->hasMany(StorePurchase::class);
    }

    /**
     * @return HasOne<GoogleCalendarConnection, $this>
     */
    public function googleCalendarConnection(): HasOne
    {
        return $this->hasOne(GoogleCalendarConnection::class);
    }

    /**
     * The Apple and Google identities the account signs in with from the native apps.
     *
     * @return HasMany<SocialAccount, $this>
     */
    public function socialAccounts(): HasMany
    {
        return $this->hasMany(SocialAccount::class);
    }

    /**
     * @return HasOne<IcsFeed, $this>
     */
    public function icsFeed(): HasOne
    {
        return $this->hasOne(IcsFeed::class);
    }

    /**
     * Whether the account has the paid features (no weekly limit on new tasks, Google Calendar, the ICS feed, MCP).
     * Always true on a self-hosted instance; in SaaS mode it needs a paid plan, bought on the web (Stripe) or in a
     * native app's store. Without it the account still syncs, as a free account ({@see FreeTier}).
     */
    public function hasAccess(): bool
    {
        return ! config('saas.enabled') || $this->hasPaidPlan();
    }

    /**
     * The entitlement the clients show (the web's shared `account` prop, the app API's `/me` and store purchases):
     * `free` is the weekly limit of a free account (SaaS mode, no plan), null otherwise.
     *
     * @return array{hasAccess: bool, plan: string|null, free: array{weeklyLimit: int, createdThisWeek: int, resetsAt: string}|null}
     */
    public function accountSummary(): array
    {
        $plan = $this->plan();

        return [
            'hasAccess' => $this->hasAccess(),
            'plan' => $plan?->value,
            'free' => FreeTier::appliesTo($this) ? FreeTier::summary($this) : null,
        ];
    }

    /**
     * The plan that gives access in SaaS mode (null when it is off): lifetime
     * (bought on the web or in a store) wins, then a Stripe subscription that is
     * active or cancelled but still in its paid period, then a store
     * subscription. Weekly and Monthly are the same `default` subscription on
     * different prices, told apart by the price.
     */
    public function plan(): ?Plan
    {
        if (! config('saas.enabled')) {
            return null;
        }

        $storePlan = $this->storePlan();

        return match (true) {
            $this->hasLifetime(), $storePlan === Plan::Lifetime => Plan::Lifetime,
            $this->subscribed('default') => app(StripeCatalog::class)->subscriptionPlan($this->subscription('default')?->stripe_price),
            default => $storePlan,
        };
    }

    /**
     * Lifetime or a valid subscription: what `plan()` checks, without asking which subscription it is (so it never
     * asks Stripe).
     */
    private function hasPaidPlan(): bool
    {
        return $this->hasLifetime() || $this->subscribed('default') || $this->storePlan() !== null;
    }

    /**
     * The plan given by the store purchases that grant access now (lifetime first, then the subscription that runs
     * longest), or null. Reads the loaded `storePurchases` relation: unset it after writing one.
     */
    public function storePlan(): ?Plan
    {
        return $this->storePurchase()?->plan();
    }

    /**
     * The store purchase the plan comes from, with the precedence of `plan()`: a web lifetime wins over any store
     * purchase, a store lifetime over a Stripe subscription, and a Stripe subscription that gives access over a store
     * subscription. Null when the plan is not from a store or SaaS mode is off.
     */
    public function planStorePurchase(): ?StorePurchase
    {
        $purchase = config('saas.enabled') && ! $this->hasLifetime() ? $this->storePurchase() : null;

        return $purchase !== null && ($purchase->plan() === Plan::Lifetime || ! $this->subscribed('default')) ? $purchase : null;
    }

    /**
     * The store subscriptions the store keeps charging (see `StorePurchase::renews()`) next to the purchase the plan
     * comes from (a web or store lifetime, a Stripe subscription or a longer store subscription), so the user can be
     * told to cancel them there; the one that runs longest first. Empty with SaaS mode off.
     *
     * @return Collection<int, StorePurchase>
     */
    public function renewingStoreSubscriptions(): Collection
    {
        if (! config('saas.enabled')) {
            return new Collection;
        }

        $planPurchase = $this->planStorePurchase();

        return $this->storePurchases
            ->filter(fn (StorePurchase $purchase) => $purchase->renews() && $purchase->grantsAccess() && ! $purchase->is($planPurchase))
            ->sortByDesc(fn (StorePurchase $purchase) => $purchase->expires_at?->getTimestamp() ?? 0)
            ->values();
    }

    /**
     * The store purchase that gives access now (lifetime first, then the subscription that runs longest), or null.
     * Reads the loaded `storePurchases` relation: unset it after writing one.
     */
    public function storePurchase(): ?StorePurchase
    {
        // Lifetime has no end, so it sorts first.
        return $this->storePurchases
            ->filter(fn (StorePurchase $purchase) => $purchase->grantsAccess())
            ->sortByDesc(fn (StorePurchase $purchase) => $purchase->expires_at?->getTimestamp() ?? PHP_INT_MAX)
            ->first();
    }

    public function hasLifetime(): bool
    {
        return $this->lifetime_purchased_at !== null;
    }

    /**
     * The user's IANA time zone, as their browser last reported it on sync,
     * or the app's when it never did. Use it for anything scheduled in the
     * user's local time.
     */
    public function timezoneOrDefault(): string
    {
        return $this->timezone ?? config()->string('app.timezone');
    }
}
