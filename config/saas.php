<?php

return [

    /*
    |--------------------------------------------------------------------------
    | SaaS mode
    |--------------------------------------------------------------------------
    |
    | Off by default: a self-hosted instance has free accounts that sync and no
    | billing at all. When on (plainweek.eu), an account without a paid plan
    | (weekly or monthly subscription, or lifetime) syncs as a free account,
    | with a weekly limit on new tasks. Guests still plan locally.
    |
    */

    'enabled' => (bool) env('SAAS_ENABLED', false),

    /*
    | Stripe prices, referenced by lookup key (never by ID) so test and live
    | mode share the same configuration.
    */

    'prices' => [
        'weekly' => env('STRIPE_PRICE_WEEKLY', 'plainweek_weekly'),
        // Optional: Monthly is offered only once a price with this lookup key exists in Stripe.
        'monthly' => env('STRIPE_PRICE_MONTHLY', 'plainweek_monthly'),
        'lifetime' => env('STRIPE_PRICE_LIFETIME', 'plainweek_lifetime'),
    ],

    /*
    | Free accounts (no plan): how many new tasks they may create per ISO
    | week, in the user's time zone. Applies to the web sync and the app API
    | alike. Tasks made before signing up never count.
    */

    'free_weekly_task_limit' => 5,

    /*
    | Stripe coupon applied to lifetime purchases (e.g. "LAUNCH75"). Empty
    | means no discount.
    */

    'launch_coupon' => env('SAAS_LAUNCH_COUPON') ?: null,

    /*
    | Stripe promotion code shown on the landing card and prefilled on the plan
    | choice while anyone can still use it (e.g. "FOUNDER20"). It disappears on
    | its own once used up, expired or deactivated. Empty means none.
    */

    'featured_promotion_code' => env('SAAS_FEATURED_PROMOTION_CODE') ?: null,

    /*
    | A promotion code that has run out (e.g. "FOUNDER20"), still shown on the
    | landing card's Lifetime plan as sold out. Shown as written, without
    | asking Stripe, and never usable from there. Empty means none.
    */

    'sold_out_promotion_code' => env('SAAS_SOLD_OUT_PROMOTION_CODE') ?: null,

    /*
    | Who sells the service, shown in the terms and privacy pages.
    */

    'seller' => [
        'name' => env('SAAS_SELLER_NAME', 'the Plain Week operator'),
        'email' => env('SAAS_CONTACT_EMAIL', env('MAIL_FROM_ADDRESS', 'hello@example.com')),
    ],

];
