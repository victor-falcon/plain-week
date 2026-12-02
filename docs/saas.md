# SaaS mode

Plain Week is also offered as a paid hosted service at plainweek.eu. Everything in this document is active only when
`SAAS_ENABLED=true`. The default is `false` (repository, `.env.example`, Docker image): a self-hosted instance has free
accounts that sync, no billing UI, and every route below answers `404`.

`REGISTRATION_ENABLED=false` ([self-hosting.md](./self-hosting.md#closing-sign-up)) also works in SaaS mode: existing
subscribers keep logging in, and the landing card shows the plans without their sign-up buttons.

Single sign-on with an external OIDC IdP ([self-hosting.md](./self-hosting.md#oidc--single-sign-on)) is off in SaaS
mode: `OIDC_ENABLED` defaults to `false` when `SAAS_ENABLED=true`, so plainweek.eu needs no extra variable, and
`/auth/oidc/*` answer `404` there. Only an explicit `OIDC_ENABLED=true` would turn it on.

## Product rules

- No trials. An account without a plan is a [free account](#free-accounts): it syncs on the web and in the native
  apps, with a limit of 5 new tasks per week. Tasks made before signing up (a guest's tasks, the demo tasks) never
  count. Guests still use the planner locally in the browser, exactly as on a self-hosted instance.
- Paid features: no weekly limit, Google Calendar, the ICS feed and the MCP server. Web Push notifications are for
  every account, free ones included.
- Three plans, all VAT-inclusive Stripe prices referenced by lookup key:
    - **Weekly**: a Cashier subscription (type `default`) on `STRIPE_PRICE_WEEKLY` (`plainweek_weekly`).
    - **Monthly**: the same `default` subscription on `STRIPE_PRICE_MONTHLY` (`plainweek_monthly`). Optional: it is
      offered (paywall, landing card, checkout) only while an active price with that lookup key exists in Stripe, so an
      instance keeps working before it is created. Both answers are cached for an hour, so a price created or archived
      in Stripe shows up or goes away within the hour; until then, `/billing/checkout/monthly` and its promotion-code
      check answer `404`. Offered, it is the recommended card on the paywall and the landing card, and Settings › Billing
      shows it like Weekly ("Renews every month", "Upgrade to lifetime"). To launch it, create a recurring monthly
      price on its own product with the lookup key `plainweek_monthly` (test and live mode) and add it to the customer
      portal's plan switching.
    - **Lifetime**: a one-time Checkout payment on `STRIPE_PRICE_LIFETIME` (`plainweek_lifetime`), with the coupon in
      `SAAS_LAUNCH_COUPON` applied when it is set and valid (`LAUNCH75`: 75% off).
- Flow: landing card (guests, first visit) → register ("Save your week") → paywall (`/plans`, "Your week, without
  limits": Monthly or Weekly, or "Continue free" to the planner) → Stripe Checkout → back to the planner. All are
  floating cards over the planner (see [style.md](./style.md#landing-card)). A plan picked on the landing card (Monthly
  or Weekly) opens the paywall on that plan after signing up.
- **One-time Lifetime offer.** The first time an account presses "Continue free" on the paywall, the paywall card
  turns into the Lifetime offer ("Pay once and forget about it", the Lifetime price "once", "Buy for €49.99" through
  the usual Lifetime checkout, or "Continue free" to the planner). Opening it calls `POST /billing/lifetime-offer/seen`,
  which sets `users.lifetime_offer_seen_at` once; `/plans` passes it as `lifetimeOfferSeen`, and from then on
  "Continue free" goes straight to the planner. It never opens on its own again for that account (Lifetime stays in Settings ›
  Billing; it is no longer on the landing card or the plan choice). If that request fails (offline), the offer may show once more.
- **Celebration.** After a payment, the planner shows a celebration card once ("It's yours, {first name}!", the plan
  now active, the reminders tip while the instance has Web Push, "Go to my week"). The server flashes it
  (`Inertia::flash('celebration', ['plan' => …])`) from `/billing/success` when the session is fulfilled, and from
  `/plans?processing=1` when its polling (started by that success redirect, a session flag) finds the payment
  confirmed; a reload or a revisited polling URL never shows it again.

## Sign-up answers

Registration (`App\Actions\Fortify\CreateNewUser`) stores two extra columns on `users`:

- `referral_source`: the optional "How did you hear about Plain Week?" select on the register card, shown only in SaaS
  mode. Stable slugs from `App\Enums\ReferralSource`: `x`, `substack`, `reddit`, `hacker_news`, `friend`, `other`;
  `null` when skipped. With SaaS mode off the field is not shown and anything sent is ignored.
- `locale`: set on every sign-up (SaaS mode or not) from the request's `Accept-Language`
  (`getPreferredLanguage(['en', 'es'])`): `es` when Spanish is preferred, otherwise `en`. It is meant for
  emails sent to the account (nothing reads it yet); the app UI itself stays in English.

## Entitlement

`User::hasAccess()` is the single check: always `true` with SaaS mode off; otherwise the account has lifetime access
(`users.lifetime_purchased_at` set), a `default` subscription that Cashier considers valid (active, or cancelled but
still in its paid period), or a store purchase ([Google Play](#google-play), [App Store](#app-store)) that gives access. `User::plan()` returns
`Plan::Lifetime`, `Plan::Monthly`, `Plan::Weekly` or `null`: lifetime wins (bought on the web or in a store), then the
Stripe subscription, then a store subscription. Weekly and Monthly are one subscription type, so `plan()` tells them apart by the subscription's price:
`StripeCatalog::subscriptionPlan()` answers Monthly when that price bills every month, Weekly otherwise. It goes by the
interval, not by the current `plainweek_monthly` price, so subscribers on a replaced or archived price keep their plan;
a price's interval never changes, so it is asked once and cached for good. While Stripe cannot be reached it answers
Weekly (and waits a minute before asking again); `hasAccess()` never asks Stripe, so access is never affected.

It is used by:

| Where                                        | Effect without access                                                                    |
| -------------------------------------------- | ---------------------------------------------------------------------------------------- |
| `/`, `sync/*` and `/api/v1/sync/*`           | No `EnsureHasAccess`: syncs as a [free account](#free-accounts), 5 new tasks a week      |
| Inertia shared props                         | `saas.enabled`, `account: { hasAccess, plan, free } \| null` (null for guests)           |
| `SyncProvider` and the sync engine           | Syncs; `limited` tasks are held back, the [limit sheet](#free-accounts-on-the-web) opens |
| `EnsureHasAccess` on Google Calendar connect | Redirect to `/plans` (the page and disconnecting stay reachable)                         |
| `EnsureHasAccess` on enabling the ICS feed   | Redirect to `/plans` (disabling stays reachable); the feed URL itself answers `402`      |
| MCP server `tools/call` (`/mcp`)             | A tool error saying a plan is needed, with the `/plans` URL (`get_profile` works)        |
| Web Push (settings, subscriptions, sending)  | Nothing: every account gets its notifications, free ones included                        |

`account.free` is the [weekly count](#free-accounts) of a free account (`null` with a plan or on a self-hosted
instance).

Settings (profile, security, data) stay reachable without a plan, so an account can always export its tasks or be
deleted; the paywall links to the export. Deleting the account (Settings › Profile or `DELETE /api/v1/me` from an app)
cancels a running subscription (weekly or monthly) at once in Stripe first, and stops if Stripe can't be reached; see
[architecture.md](./architecture.md#account-deletion). A Google Play subscription stops renewing too
([Deleting the account](#deleting-the-account)). A subscription whose payment failed (`past_due`, `incomplete`) gives
no access but blocks a second subscription checkout (weekly or monthly): Settings › Billing shows it with the portal to
fix the card. A subscriber never gets a second subscription either: switching between Weekly and Monthly is done in
the Stripe customer portal, which must list both prices as products customers can switch to (Dashboard › Settings ›
Billing › Customer portal › Subscriptions).

When the plan comes from a store purchase ([Google Play](#google-play), [App Store](#app-store)), with the precedence of
`User::plan()` (a web lifetime, then a Stripe subscription that gives access, win over a store subscription; a store
lifetime wins over a Stripe subscription), Settings › Billing gets a `storePurchase` prop: the store (`app_store` or
`google_play`), its plan, its state (`active`, `canceled`, `grace_period`), `expiresAt` (null for lifetime),
`purchasedAt` (null when the store does not say: Google Play) and `manageUrl` (`StorePurchase::manageUrl()`, null for
lifetime), from `User::planStorePurchase()` (built on `storePurchase()`, the purchase `storePlan()` reads). The page
shows "Renews on …", "Ends on …" or the failed renewal (a store lifetime: where and, when known, when it was bought),
says the plan is managed in that store and links, in a new tab, to its page: Google Play's subscription itself
(`https://play.google.com/store/account/subscriptions?sku=<product>&package=<GOOGLE_PLAY_PACKAGE_NAME>`, the plain list
without a package name) or `https://apps.apple.com/account/subscriptions`. A store subscription that keeps renewing next
to the plan (a web or store lifetime, a Stripe subscription, a longer store subscription) is listed in
`renewingStoreSubscriptions` (`User::renewingStoreSubscriptions()`, same shape, longest first): the page notes each one
with its plan and renewal date (or its failing payment in the grace period) and links to cancel it. The Stripe portal button shows only for a Stripe customer, as before, and "Upgrade to lifetime" is not
offered over a store plan.

`users.lifetime_offer_seen_at` records when the account was shown the one-time Lifetime offer (null = never), so the
offer is shown once; it has no effect on access.

## Free accounts

The web and the native apps (plain-week-apps) sync accounts without a plan, so a new user can plan for real before
paying. After signing up or logging in, a free account lands on the planner (Fortify's `home`, `/`); `/plans` stays
reachable for it. `App\Billing\FreeTier`:

- **Who.** SaaS mode on and `hasAccess()` false. Never with SaaS mode off (self-hosted accounts have no limit), and an
  account with a plan never sees any of this.
- **Where.** `/sync/push` and `/sync/pull` (the web) and `/api/v1/sync/push` and `/api/v1/sync/pull` (the apps), the
  same `SyncController`; none has `EnsureHasAccess`. Pull is never limited.
- **The limit.** At most 5 new tasks per ISO week (`saas.free_weekly_task_limit`): Monday 00:00 to the next Monday
  00:00 in the user's time zone (`User::timezoneOrDefault()`, from the app's `X-Timezone` header).
- **What counts.** A row that becomes a task the user created (`Task::startsCounting()`): it was never counted
  before, it is live (`deleted_at` null) and standalone (`series_id` null). So:
    - a new task counts once, and **a new series counts as one task** (one thing the user created; its occurrences are
      computed, not stored);
    - exception rows of one of the user's stored series (`series_id` set: a moved, edited, completed or skipped
      occurrence) never count; one whose `series_id` points at anything else (an unknown id, another user's row, a
      series refused earlier in the same push, or one that comes later in the batch) counts like a new task, so the
      limit cannot be dodged by setting `series_id` (the app pushes a series before its exceptions);
    - a new id that arrives already deleted (created and deleted offline) does not count, but bringing it back to life
      later does;
    - edits, completions, moves, deletes and label names never count, and deleting a task does not give its slot back;
    - a row made **before the account existed** never counts (see [Tasks made before signing up](#tasks-made-before-signing-up)).
- **How it is counted.** `tasks.counted_at` holds the server time at which the row first started counting; it is set
  on every write path (the sync, server-side changes; an exception row counted as above is stamped by the push), so tasks created while the account had a plan count in the week
  they were made, and editing them later never counts. It is never sent to clients. Rows that existed before it got
  their `created_at` (exceptions stay `null`). The weekly count is the user's rows with `counted_at` in the week.
- **Over the limit.** The push keeps its batch semantics: everything else in the batch is applied, and each record that
  would create a task past the 5th is not stored and is listed in `limited` (in request order). The count is taken in
  the push's transaction, after the version lock, so two devices pushing at once cannot both take the last slot. The
  app keeps those records pending (the draft on its limit sheet) and pushes them again after a purchase, or the next
  week.

A free account's push response adds two keys (paid and self-hosted responses are unchanged):

```json
{
    "applied": ["…"],
    "rejected": [],
    "limited": ["0199e7a4-6c1e-7a0b-9f3e-2d4c5b6a7e8f"],
    "free": {
        "weeklyLimit": 5,
        "createdThisWeek": 5,
        "resetsAt": "2026-12-07T00:00:00Z"
    },
    "cursor": 42
}
```

`limited` is the `free_limit` error: the app maps a non-empty list to its limit sheet. `free` is the same object
`GET /api/v1/me` returns as `account.free`, and the web gets as the shared `account.free` prop (`null` for an account
with a plan or on a self-hosted instance):
`weeklyLimit`, `createdThisWeek` (after the push) and `resetsAt`, when the week starts over (UTC).

It limits creating, not storing: a series is one task however many weeks it repeats, and editing an existing task
never counts. Tasks pushed after being made offline count in the week they reach the server.

Google Calendar is not fed by a free account's pushes (a calendar connected while it had a plan stays as it was).

### Free accounts on the web

The web client syncs a free account like any other and estimates the limit locally, so a sixth task is stopped
before it is made, offline too ([architecture.md](./architecture.md#free-accounts-libbilling)):

- The planner's new-task row and Duplicate check the estimate first. At the limit the limit sheet opens
  ([style.md](./style.md#limit-sheet)): the three plans (Monthly preselected), "Not now" and a close button. A typed
  task is kept as a draft, created as a task once the account has a plan (after Checkout) or the limit has room again
  (the next week).
- A push the server still refuses (another device, a clock off) keeps those tasks on the device, held back from
  pushes until the account has a plan or the week is over, and opens the same sheet.
- The planner never redirects to `/plans`. The account menu has "Choose a plan", and Settings › Billing shows "Free
  plan" with "{used}/5 new tasks this week, resets Monday" and "Choose a plan".
- Guests have no limit (their tasks stay on the device), and a self-hosted instance never shows any of it.

### Tasks made before signing up

A guest plans locally, then signs up: the first sync pushes everything the guest made (and the demo tasks the guest
kept). Those never count. `PushTasks` compares the record's client `created_at` with the account's `users.created_at`:
a row never counted whose `created_at` is earlier is stored with `counted_at` set to the Unix epoch
(`Task::markNeverCounted()`), outside every week. So it is never limited (also past the week's 5th task), and
`Task::startsCounting()` stays false for good: editing, completing, deleting or bringing it back never counts it. It
applies to every push (web and app API, with or without a plan), so a guest's tasks never count later either, if a
plan lapses in the same week. No migration: `counted_at` already existed.

Accepted risk: it trusts the client's `created_at`. A custom client could backdate new tasks to dodge the limit; the
official clients set it when the task is made. The limit is a nudge to upgrade, not a security boundary, so the
simpler rule wins. Two consequences of comparing a device's clock with the server's, also accepted:

- A device whose clock runs behind exempts the tasks it makes in that gap right after signing up; one that runs ahead
  counts a guest's tasks made in that gap before. Those over the limit are `limited`, not lost: the client keeps them
  pending.
- The rule is about the account's age, not about the first sync: a guest's tasks made on another device before the
  account existed never count whenever they arrive, while a guest session started after it (a new browser, after
  logging out) counts like any new task.

## Routes

All behind `EnsureSaasEnabled` (`404` when SaaS mode is off), in `routes/billing.php` and `bootstrap/app.php`:

| Route                                 | Name                          | Notes                                                                                                                                                |
| ------------------------------------- | ----------------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------- |
| `GET /plans`                          | `billing.plans`               | `auth`. The paywall (Inertia `billing/plans`, a card over the planner); `?processing=1` polls until a pending payment is confirmed. JSON: prices     |
| `GET\|POST /billing/checkout/{plan}`  | `billing.checkout`            | `auth`, `weekly`, `monthly` or `lifetime`. Inertia: external redirect to Checkout; plain JSON: `{ url }` (`409` if already owned)                    |
| `POST /billing/promotion-code/{plan}` | `billing.promotion-code`      | `auth`. Checks a promotion code for a plan: `{ code, price }` with the price it gives, or `422`                                                      |
| `GET /billing/success`                | `billing.success`             | `auth`. Checkout's success URL: fulfills the session right away (idempotent), then `/` (with the celebration) or `/plans?processing=1`               |
| `POST /billing/lifetime-offer/seen`   | `billing.lifetime-offer.seen` | `auth`, `throttle:10,1`. The one-time Lifetime offer was shown: sets `lifetime_offer_seen_at` if it is null (idempotent), `204`                      |
| `GET /billing/portal`                 | `billing.portal`              | `auth`. Redirects to the Stripe customer portal (cancel, payment method, invoices)                                                                   |
| `GET /settings/billing`               | `billing.edit`                | `auth`. Settings › Billing: plan, renewal date, portal or store, "Upgrade to lifetime"                                                               |
| `GET /billing/prices`                 | `billing.prices`              | Public, `throttle:60,1`. `{ plans }`: the prices formatted from Stripe (cached an hour; `monthly` is `null` without its price) and the featured code |
| `GET /terms`, `GET /privacy`          | `legal.*`                     | Public. Terms of Service and Privacy Policy (seller from `SAAS_SELLER_NAME` / `SAAS_CONTACT_EMAIL`)                                                  |
| `POST /stripe/webhook`                | `cashier.webhook`             | Outside the web group, Stripe signature checked with `STRIPE_WEBHOOK_SECRET`                                                                         |
| `POST /api/v1/billing/google-play`    | `api.billing.google-play`     | App API (`auth:api`, `throttle:api`). Verifies a Google Play purchase; see [Google Play](#google-play)                                               |
| `POST /google-play/rtdn`              | `google-play.rtdn`            | Outside the web group, `?token=` checked against `GOOGLE_PLAY_RTDN_TOKEN`. Google Play real-time developer notifications                             |
| `POST /api/v1/billing/app-store`      | `api.billing.app-store`       | App API (`auth:api`, `throttle:api`). Verifies App Store transactions offline; see [App Store](#app-store)                                           |
| `POST /webhooks/app-store`            | `app-store.webhook`           | Outside the web group, no auth (the payload is signed), `throttle:120,1`. App Store Server Notifications v2                                          |

`GET` on the checkout route lets a guest pick a plan before having an account: `auth` stores it as the intended URL,
and Fortify sends the user back to it after logging in or registering.

## Checkout

`App\Billing\StartCheckout` builds the session: the Stripe customer (Cashier, prefilled with the account email),
`automatic_tax` (Stripe Tax, `Cashier::calculateTaxes()`), billing address and tax ID collection,
`consent_collection[terms_of_service]=required` with a custom text where the customer asks for immediate access and
waives the EU 14-day withdrawal right, and success/cancel URLs back to the app. Lifetime adds the launch coupon and an
invoice. Prices and the coupon are looked up by `App\Billing\StripeCatalog` and cached for an hour.

The terms-of-service consent needs a Terms of Service URL in the Stripe Dashboard (Settings › Public details).
Checkout passes `managed_payments[enabled]=false`: the owner is the seller and Stripe only the processor (Managed
Payments, on by default on new accounts, would make Stripe the merchant of record and rejects `custom_text`). The
billing address entered in Checkout is saved on the customer (`customer_update[address]=auto`) for Stripe Tax.

## Promotion codes

The plan choice has a "Have a code?" link that reveals a code field. "Apply" asks `POST /billing/promotion-code/{plan}`
for the price the code gives and shows it as the amount due today; changing the plan checks the code again. "Continue
to payment" sends the typed code with the checkout request (`code`), and the server checks it again.

`App\Billing\PromotionCodes` looks the code up in Stripe (`promotion_codes?code=…&active=true`, case-insensitive) and
accepts it only when the promotion code is active, not expired and not used up, not made for another customer, its
coupon is valid, applies to the plan's product (`applies_to`, if set), is in the price's currency (an amount off) and the price reaches the code's
minimum amount. Anything else is a validation error next to the field ("This code isn't valid for this plan."), and no
Checkout session is opened. Restrictions only Stripe can check (first-time customers only) surface when the session is
created and give the same error. When Stripe cannot be reached the field says "Could not check the code. Please try
again." instead. The check endpoint allows 10 requests a minute per user. A valid code goes to Checkout as `discounts[0][promotion_code]` **instead of** the launch
coupon: Stripe allows one discount per session, so they never stack. Checkout's own code box
(`allow_promotion_codes`) stays off, since it cannot be combined with an applied discount.

### Featured code

`SAAS_FEATURED_PROMOTION_CODE` (e.g. `FOUNDER20`) shows one promotion code to everyone while it can be used.
`PromotionCodes::featured()` looks it up like a typed code, with no customer (a code made for one customer is never
featured; "first-time customers only" is fine, since visitors are new), and picks the first plan it applies to,
Lifetime, then Monthly (when offered), then Weekly. The answer is cached for 10 minutes (a minute after a Stripe error), so once the code is used up,
expired or deactivated it disappears on its own, with no deploy (it can still show for up to those 10 minutes; Checkout
checks it again anyway). It fails closed: an unknown code or any error while asking Stripe hides it, and the prices
still show. The prices (`GET /billing/prices` and the paywall's `plans` prop) then carry
`featured: { code, plan, price, free, percentOff }`, or `null`; the price is computed from the Stripe coupon
(`percentOff` is the coupon's percent off, `null` for an amount off), and how many uses are left is never sent.

The landing card shows that plan at the code's price, the price without it struck through and "€3.99 with code
EARLY50" ("Use code FOUNDER20" when it makes the plan free); the code is a button that copies it. The landing card
offers Monthly and Weekly only, so a code for Lifetime is not shown there (Lifetime is only offered after declining
them). The paywall opens the
code field with the code typed in and checks it right away when the selected plan is the code's plan (or when the user
switches to it); on the other plan the field is emptied and closed, so the code never blocks that checkout. Once the
user edits the field the code is theirs and follows the usual rules. Checkout checks it again as for any typed code.
The landing's offline copy of the prices (`localStorage`) never shows the code: it appears once the server confirms
it.

### Sold-out code

`SAAS_SOLD_OUT_PROMOTION_CODE` (e.g. `FOUNDER20`) names a code that has run out. The landing card used to show it on
its Lifetime plan; since the landing card no longer offers Lifetime, nothing shows it now. It is sent as written in the prices (`soldOut: { code }`, or `null`), without asking Stripe, so it also
stays in the offline copy. The copy is fixed, so it is meant for a free founder code. While the same code is also the
featured one and can still be used, it is not sent as sold out. Typing it at checkout is still checked by Stripe as usual (and refused once used up).

A 100% code on Lifetime makes a no-cost order: the button reads "Continue" instead of "Continue to payment", Checkout asks for no card and completes with `payment_status` =
`no_payment_required`, which grants lifetime like a paid session (on return and from the webhook). There is no payment
intent, so `lifetime_payment_id` stays empty and no refund can revoke it; remove such a grant with
`plainweek:grant-lifetime --revoke`.

To add a code, in the Stripe Dashboard (test and live mode separately):

1. **Product catalog › Coupons › Create coupon**: percent or amount off (amount off in EUR), duration `once` (for
   Weekly, `once` discounts only the first week; a `forever` coupon discounts every week, and the plan choice still
   shows only the first week's price), and under **Apply to specific products** pick the Lifetime and/or
   Weekly product.
2. In the coupon, **Promotion codes › Create code**: the customer-facing code (e.g. `PWFRIENDS26`), and optionally a
   maximum number of redemptions, an expiry date, first-time customers only or a minimum amount.

No deploy or configuration change is needed: codes are looked up when used. To stop a code, archive it (or its
coupon) in the Dashboard.

## Fulfillment and webhooks

`App\Billing\FulfillCheckout` applies a completed session, both from the success redirect (so the user never waits for
the webhook) and from the webhook (so it also happens when the user never comes back). Webhooks, handled by
`App\Http\Controllers\Billing\WebhookController` (Cashier's controller plus):

| Event                                                                    | Effect                                                              |
| ------------------------------------------------------------------------ | ------------------------------------------------------------------- |
| `checkout.session.completed`, `checkout.session.async_payment_succeeded` | A paid lifetime session grants lifetime (stores the payment intent) |
| `charge.refunded`                                                        | A full refund of the lifetime payment intent revokes lifetime       |
| `customer.subscription.*`, `customer.*`, `invoice.*`                     | Cashier: stores and updates the subscription; deleted ends access   |

Buying lifetime while subscribed weekly cancels the subscription at the end of its paid period (retried with the
webhook if Stripe fails). Not handled automatically: refunds of weekly payments (cancel in the portal or Dashboard),
lost disputes and a second lifetime payment (refund it in the Dashboard; the last payment is the one a refund revokes).

The webhook refuses every event (`503`) while `STRIPE_WEBHOOK_SECRET` is empty, since Cashier would otherwise skip
the signature check.

## Google Play

The Android app (plain-week-apps) sells the same three plans with Play Billing: the subscription products
`plainweek_weekly` and `plainweek_monthly` and the one-time product
`plainweek_lifetime` (`Plan::storeProductId()`). The app reports every purchase and restore to the server, which
verifies it with Google and turns it into access, so the web and the other devices see the same plan. Code in
`App\Billing\GooglePlay`; rows in `store_purchases` ([architecture.md](./architecture.md#tables)).

### Verifying a purchase

`POST /api/v1/billing/google-play` with `{ "product_id": "plainweek_monthly", "purchase_token": "…" }` (a Bearer token,
like the rest of the App API; it works without a plan). `GooglePlayPurchases::verify()`:

1. Asks the Google Play Developer API: `purchases.subscriptionsv2.get` for Weekly and Monthly (the line item's product
   must be the one sent), `purchases.products.get` for Lifetime.
2. Stores the purchase (one row per token; reporting it again updates it): the state, the end of the paid period
   (`expires_at`, the latest line item expiry; null for lifetime) and the order id.
3. Acknowledges it when it gives access and Google says it is not acknowledged yet (Google refunds a purchase left
   unacknowledged for three days). A failed acknowledge is reported and retried by the next report or notification of
   the purchase; it never fails the request.
4. A purchase that replaces another (`linkedPurchaseToken`: an upgrade, downgrade or resubscribe) marks the old row
   `replaced` once the new one gives access (a pending upgrade leaves the paid purchase running).
5. Sends the [welcome email](#welcome-email) the first time the account has access.

Answers:

| Status | When                                                                                                                                  |
| ------ | ------------------------------------------------------------------------------------------------------------------------------------- |
| `200`  | `{ purchase: { productId, state, expiresAt }, account: { hasAccess, plan, free } }`                                                   |
| `422`  | Invalid request (Laravel's validation shape), or `code: purchase_not_found`: Google knows no purchase of that product with that token |
| `409`  | `code: purchase_owned_by_another_account`: the token is already linked to another account                                             |
| `503`  | `code: store_not_configured` (no service account on the instance) or `store_unavailable` (Google could not be reached): retry later   |
| `404`  | SaaS mode off (a self-hosted instance sells nothing)                                                                                  |

Every error has `message` and, except a plain validation error, a stable `code` for the app.
`account` is what `GET /api/v1/me` answers, so the app can update its plan from this response alone. A pending
purchase (paid in cash at a shop, for example) is stored as `pending` and gives no access until Google's notification
says it is paid.

A purchase gives access to one account: the first account that reports a token keeps it. Restoring the purchases on
another Plain Week account answers `409`; there is no transfer (the app should say the purchase belongs to another
account and offer to sign in with it). Purchases by Play license testers (`testPurchase`) count like real ones, so
internal testing works against plainweek.eu.

Google states map to `App\Billing\StorePurchaseState`: `ACTIVE` → `active`, `CANCELED` (auto-renew off) → `canceled`,
`IN_GRACE_PERIOD` → `grace_period`, `ON_HOLD`, `PAUSED`, `PENDING`, and anything else → `expired`; for lifetime,
`purchaseState` 0 → `active`, 2 → `pending`, 1 (refunded) → `revoked`. A store purchase gives access while its state is
`active`, `canceled` or `grace_period` and, for a subscription, `expires_at` is in the future: a subscription ends on
time even if a notification is lost. In its grace period a subscription keeps access past `expires_at` (Google may
report the end of the paid period), until a notification puts it on hold, or at most 30 days.

### Entitlement

`User::storePlan()` is the plan of the store purchases that give access now (lifetime first, then the subscription that
runs longest); `hasAccess()` and `plan()` include it as described in [Entitlement](#entitlement). With it the
[free tier](#free-accounts) stops applying. On the web the account syncs, and Checkout refuses what it already has: a second
subscription (`409` / "You already have this plan.") and, after a Play lifetime, lifetime. A Play subscriber may still
buy lifetime on the web (from the plan choice: Settings › Billing does not offer it); the Play subscription then keeps
renewing until cancelled in Google Play (the server does not cancel it). `users.lifetime_purchased_at` stays for web and
manual grants only.

Settings › Billing on the web shows a Play plan with its renewal or end date and a link to the subscription in Google
Play, where it is cancelled, and points out a Play subscription that keeps renewing next to a web lifetime
([Entitlement](#entitlement)).

### Deleting the account

Deleting the account (Settings › Profile or `DELETE /api/v1/me`) first stops every Play subscription of the account
that still renews (`active`, `grace_period`, `on_hold`, `paused`), as the developer: `purchases.subscriptionsv2.cancel`
with `DEVELOPER_REQUESTED_STOP_PAYMENTS`, which can't be restored and refunds nothing (the paid period runs out, like
the Stripe cancellation gives no refund). Google is asked where each one stands first (`subscriptionsv2.get`), so one
whose stored state lags behind but already stopped renewing is not cancelled again; one Google no longer knows
(`404`/`410`) counts as cancelled (reported when it should still be paid for, since a wrong package or key looks the
same). A refused cancel is checked against Google again: it blocks only while the subscription still renews, so a user
who cancelled in Google Play meanwhile is not stuck. When Google can't be reached, or refuses the cancel of a
subscription that renews, the account is not deleted (the message suggests trying again or cancelling in Google Play
first): Settings shows an error toast and the API answers `503` with `code: store_unavailable` (plus
`error: temporarily_unavailable`, as for any other failure), so the app can say so and let the user retry. An instance
without a service account can't cancel anything: that is reported and the account deleted. Lifetime purchases need nothing. The `store_purchases` rows go with the user, and later
notifications for their tokens are ignored. The delete dialog on the web says "Your Google Play subscription will be
cancelled" when there is one and the instance has a service account; for an App Store subscription see
[App Store](#app-store).

### Real-time developer notifications

Google publishes subscription and purchase changes to a Cloud Pub/Sub topic; a push subscription posts them to
`POST /google-play/rtdn?token=<GOOGLE_PLAY_RTDN_TOKEN>`. The shared token in the URL is the credential (compared in
constant time; `403` when wrong, `503` while it is not set). Each notification names a purchase token:

- a token not in `store_purchases` (a purchase the app has not reported yet, another package, a test notification)
  is acknowledged and ignored: it is verified when the app reports it;
- `subscriptionNotification` and `oneTimeProductNotification` (purchased, renewed, canceled, in grace period, on
  hold, recovered, paused, restarted, expired, revoked…): the purchase is verified again with Google and its row
  updated, acknowledging it if it still needs it;
- `voidedPurchaseNotification` (refund or chargeback): verified again too. A revoked subscription shows as expired and
  a refunded lifetime as cancelled (`revoked`); a refund of one old order of a subscription that still runs changes
  nothing.

A subscription Google no longer knows (`404`/`410`) becomes `expired` once its paid period is over; before that a
missing answer is treated like an outage, since a wrong package or key looks the same, so a paying user never loses
access to a misconfiguration.

Any `2xx` acknowledges the message; when Google cannot be reached the answer is `503` and Pub/Sub retries it. The
secret is in the URL, so keep query strings of `/google-play/rtdn` out of access logs (or rotate the token if they
leak).

### Setup

1. **Service account.** In Google Cloud (the project linked to the Play Console), enable the Google Play Android
   Developer API, create a service account and a JSON key for it. In the Play Console, **Users and permissions ›
   Invite new users**, add the service account's email with the app's permissions **View financial data, orders and
   cancellation survey responses** and **Manage orders and subscriptions** (the latter is needed to cancel a
   subscription when its account is deleted). It can take up to a day before the API accepts it.
2. Set `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` to the key's JSON (or `GOOGLE_PLAY_SERVICE_ACCOUNT_PATH` to its file) and
   check `GOOGLE_PLAY_PACKAGE_NAME`. The server signs a JWT with the key (RS256, openssl) and exchanges it for an
   access token (cached until it expires); no Google SDK.
3. **Notifications.** In Google Cloud › Pub/Sub, create a topic (`play-rtdn`) and grant
   `google-play-developer-notifications@system.gserviceaccount.com` the **Pub/Sub Publisher** role on it. Create a
   **push** subscription on the topic with the endpoint `https://plainweek.eu/google-play/rtdn?token=<secret>`, where
   `<secret>` is a long random string (`openssl rand -hex 32`) also set as `GOOGLE_PLAY_RTDN_TOKEN`. In the Play
   Console, **Monetize › Monetization setup › Real-time developer notifications**, enter the topic's full name
   (`projects/<project>/topics/play-rtdn`) and **Send test notification** (it is acknowledged and ignored).
4. Create the products in the Play Console with the ids above.

Tests never call Google: `Tests\Support\FakeGooglePlay` replaces `GooglePlayApi` (`useGooglePlay()` in
`tests/Pest.php`), and `HttpGooglePlayApi` is tested against `Http::fake()`.

## App Store

The iOS app (plain-week-apps) sells the same three plans with StoreKit 2: the auto-renewable subscriptions
`plainweek_weekly` and `plainweek_monthly` (one subscription group) and the non-consumable `plainweek_lifetime`
(`Plan::storeProductId()`), bundle id `es.victorfalcon.plainweek`. Unlike Google Play, nothing is asked to Apple: the
app sends the transactions Apple signed (JWS), and the server verifies them offline and turns them into access. Code in
`App\Billing\AppStore`; rows in `store_purchases` with `store` = `app_store`, `purchase_token` = the original
transaction id (a subscription with all its renewals, or the lifetime purchase) and `order_id` = the newest
transaction's id ([architecture.md](./architecture.md#tables)).

### Verifying a signed payload

Every JWS (a transaction, its renewal info, a server notification) goes through `VerifySignedPayload`, which does what
Apple's App Store Server Library does in its offline mode:

- `alg` is `ES256` and `x5c` holds exactly three certificates (leaf, intermediate, root);
- the root is, byte for byte, the bundled Apple Root CA - G3 (`resources/certificates/AppleRootCA-G3.cer`, SHA-256
  `63:34:3A:BF:B8:9A:6A:03:EB:B5:7E:9B:3F:5F:A7:BE:7C:4F:5C:75:6F:30:17:B3:A8:C4:88:C3:65:3E:91:79`, valid to 2039),
  and each certificate is signed by the next one;
- the intermediate is a CA with Apple's WWDR marker (OID `1.2.840.113635.100.6.2.1`), the leaf has the App Store
  receipt-signing marker (`1.2.840.113635.100.6.11.1`);
- every certificate was valid at the payload's `signedDate`, which may not be more than 5 minutes ahead;
- the signature verifies with the leaf's P-256 key.

`AppStorePayloads` then checks the `bundleId` (`APP_STORE_BUNDLE_ID`), the environment (`Production`, and `Sandbox`
while `APP_STORE_SANDBOX` is on, the default: App Review and TestFlight buy in the Sandbox against the production
server; `Xcode` local testing is refused), a product Plain Week sells with its type (auto-renewable for Weekly and
Monthly, non-consumable for Lifetime) and, for a subscription, an `expiresDate`. Certificate revocation (OCSP) is not
checked, and the App Store Server API is not called. A missing or unreadable root certificate is a server error
(`500`), never a refused purchase.

### Reporting purchases

`POST /api/v1/billing/app-store` with `{ "signed_transaction": "<Transaction.jwsRepresentation>" }`, or
`{ "signed_transactions": [...] }` (up to 50) for a restore, with a Bearer token like the rest of the App API (it works
without a plan). The app sends it after a purchase, at launch (`Transaction.currentEntitlements`) and on a restore.

| Status | When                                                                                                                                           |
| ------ | ---------------------------------------------------------------------------------------------------------------------------------------------- |
| `200`  | `{ purchases: [{ productId, state, expiresAt }], account: { hasAccess, plan, free } }`                                                         |
| `422`  | Invalid request (Laravel's validation shape), or `code: invalid_transaction`: no transaction sent verifies (`reason` says why, for developers) |
| `409`  | `code: purchase_owned_by_another_account`: a purchase that still gives access is linked to another account                                     |
| `404`  | SaaS mode off                                                                                                                                  |

In a restore, a transaction that does not verify (a Sandbox one while they are off, a product no longer sold) is skipped; a purchase owned by another account refuses the whole request, and nothing is stored then. A purchase gives access to one account, the first that sends it;
restoring on another Plain Week account answers `409` (the app should say the purchase belongs to another account and
offer to sign in with it). A purchase linked to another account that no longer gives access (expired, revoked) is
skipped instead, since a restore sends the whole history. Deleting the account deletes its rows, so the next account
that restores the purchase gets it. Apple has no server API to cancel a subscription, so deleting the account leaves
an App Store subscription renewing: when the account has one that still renews, the delete dialog on the web says so
and links to <https://apps.apple.com/account/subscriptions>. The [welcome email](#welcome-email) goes out the first time the account has access.

The newest state wins: a later transaction of the same subscription (a renewal, an upgrade or downgrade in the group)
replaces the stored one (`purchased_at`), and the same transaction replaces it when Apple signed it later
(`signed_date`, milliseconds); an older copy (out of order, cached on a device) changes nothing. A purchase and a
notification about it are applied one after the other (row lock). States: a revoked transaction (`revocationDate`:
refunded, or family sharing removed) → `revoked`; lifetime → `active`; a subscription past its `expiresDate` →
`expired`, or `grace_period` while the renewal info has a future `gracePeriodExpiresDate`; otherwise `canceled` when the
renewal info says auto-renew is off, else `active`. Access then follows the [Google Play rules](#google-play):
`active`, `canceled` and `grace_period` give access until `expires_at` (a grace period keeps it until Apple's
`EXPIRED` notification, at most 30 days). The app's own copy carries no renewal info, so it never ends a grace period.

### Server notifications

App Store Server Notifications v2 post `{ "signedPayload": "…" }` to `POST /webhooks/app-store` (no auth: the payload
is verified the same way, and so are the transaction and renewal info inside). The transaction is applied to the
purchase it names, by the rules above: `DID_RENEW` and upgrades extend or change it, `EXPIRED` ends it, `REFUND` and
`REVOKE` revoke it, `REFUND_REVERSED` restores it, `DID_CHANGE_RENEWAL_STATUS` and `DID_FAIL_TO_RENEW` (grace period)
update the state from the renewal info. A notification about a purchase no account has claimed yet is stored without an
account (`user_id` null) and claimed with that state when the app sends it, so a refund that came first can't be undone
by an older copy of the transaction. `TEST` and notifications without a transaction are acknowledged. The answer is
`204`, or `400` for a payload that does not verify (logged as a warning, not reported, since anyone can post there;
Apple retries a non-`2xx`). `throttle:120,1` per IP.

### Setup

1. In App Store Connect › the app › **App Information › App Store Server Notifications**, choose **Version 2** and set
   both the Production and the Sandbox URL to `https://plainweek.eu/webhooks/app-store`. **Request a Test
   Notification** should answer `204`.
2. Create the products with the ids above (the subscriptions in one group).
3. `APP_STORE_BUNDLE_ID` defaults to the app's; set `APP_STORE_SANDBOX=false` once free Sandbox plans for TestFlight
   testers matter more than App Review.

Not handled, by design: `appAccountToken` is not required (ownership is the first account that sends a valid
transaction); family-shared transactions (`inAppOwnershipType` `FAMILY_SHARED`) give the plan like a purchase when the
products allow family sharing; and, as with Google Play, an App Store subscription keeps renewing after a web lifetime
purchase or the account's deletion (only the user can cancel it, on the device). Settings › Billing shows the plan with
its renewal or end date and a link to the App Store's subscriptions page ([Entitlement](#entitlement)).

Tests never need Apple: `Tests\Support\FakeAppStore` makes a certificate chain like Apple's (P-256 root,
intermediate and leaf with Apple's markers), signs transactions and notifications with it, and trusts its root.

## Welcome email

The first time an account has access, it gets one short, personal plain-text email from the founder (no branded
layout) asking what it used to plan its week before and what made it try Plain Week. `App\Billing\WelcomeNewAccount`
runs after:

- `LifetimeAccess::grant()`: a paid lifetime checkout, a free order (100% promotion code) and the manual
  `plainweek:grant-lifetime` command;
- a verified [Google Play purchase](#google-play) (reported by the app or refreshed by a notification);
- `customer.subscription.created` and `customer.subscription.updated` (Cashier's handlers, which the success redirect
  also uses through `WebhookController::storeSubscription()`), once the subscription gives access: an `incomplete` one
  waits for the update that turns it active.

It sends only in SaaS mode, only when `User::hasAccess()` is true, and only once: it claims `users.welcomed_at` with a
conditional update (`where welcomed_at is null`), so the success redirect and the webhook racing each other queue a
single mail. The mail (`App\Mail\WelcomeEmail`, views `resources/views/mail/welcome-{en,es}.blade.php`) is queued,
goes out from `MAIL_FROM_ADDRESS`, has `Reply-To: SAAS_CONTACT_EMAIL` so answers reach a person, greets the first word
of the account name (nothing when empty) and is in Spanish when `users.locale` is `es`, English otherwise. The
migration that added `welcomed_at` marks accounts that already had a plan (lifetime or any subscription) as welcomed,
so a renewal never welcomes an existing customer. A failure to queue is reported and releases the claim, so it never breaks the billing step and the next event tries again; once queued, the job retries a failing mail server 5 times over about 1.5 hours.

## Manual grants

```sh
php artisan plainweek:grant-lifetime owner@example.com          # grant without a payment
php artisan plainweek:grant-lifetime owner@example.com --revoke # remove it
```

## Configuration

| Variable                           | Default                      | Description                                                                                     |
| ---------------------------------- | ---------------------------- | ----------------------------------------------------------------------------------------------- |
| `SAAS_ENABLED`                     | `false`                      | Turns SaaS mode on                                                                              |
| `SAAS_LAUNCH_COUPON`               | (empty)                      | Stripe coupon id applied to lifetime purchases; empty = no discount                             |
| `SAAS_FEATURED_PROMOTION_CODE`     | (empty)                      | Promotion code shown on the landing card while anyone can use it (`EARLY75`); empty = none      |
| `SAAS_SOLD_OUT_PROMOTION_CODE`     | (empty)                      | Used-up promotion code sent as sold out (`FOUNDER20`), shown nowhere now; empty = none          |
| `SAAS_SELLER_NAME`                 | `the Plain Week operator`    | Seller shown in the terms and privacy pages                                                     |
| `SAAS_CONTACT_EMAIL`               | `MAIL_FROM_ADDRESS`          | Contact in the terms and privacy pages; "Send feedback" mails it; Reply-To of the welcome email |
| `STRIPE_KEY`                       |                              | Publishable key                                                                                 |
| `STRIPE_SECRET`                    |                              | Secret key                                                                                      |
| `STRIPE_WEBHOOK_SECRET`            |                              | Signing secret of the `/stripe/webhook` endpoint                                                |
| `STRIPE_PRICE_WEEKLY`              | `plainweek_weekly`           | Lookup key of the weekly price                                                                  |
| `STRIPE_PRICE_MONTHLY`             | `plainweek_monthly`          | Lookup key of the monthly price; Monthly is offered only while an active price has it           |
| `STRIPE_PRICE_LIFETIME`            | `plainweek_lifetime`         | Lookup key of the lifetime price                                                                |
| `GOOGLE_PLAY_PACKAGE_NAME`         | `com.victorfalcon.plainweek` | The Android app's package                                                                       |
| `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` | (empty)                      | The service account's JSON key itself; Google Play purchases are off without a key              |
| `GOOGLE_PLAY_SERVICE_ACCOUNT_PATH` | (empty)                      | Or the path of that JSON file (used when `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` is empty)           |
| `GOOGLE_PLAY_RTDN_TOKEN`           | (empty)                      | Secret in the Pub/Sub push URL; `/google-play/rtdn` answers `503` while it is empty             |
| `APP_STORE_BUNDLE_ID`              | `es.victorfalcon.plainweek`  | Bundle id App Store transactions and notifications must be for                                  |
| `APP_STORE_SANDBOX`                | `true`                       | Also accept Sandbox purchases (App Review, TestFlight); they are free, so testers get the plan  |

The webhook endpoint must send the events in the table above.

**Send feedback.** The account menu (users and guests) and the settings footer link to the shared `feedbackUrl` prop
(`App\Support\Feedback`). In SaaS mode it is a `mailto:` to `SAAS_CONTACT_EMAIL` with the subject "Plain Week
feedback"; with SaaS mode off, or while the address is empty or still an `example.com` placeholder, it is the project's
GitHub Discussions. Set `SAAS_CONTACT_EMAIL` on plainweek.eu.

## Local development

Put test keys in `.env` (never commit them), set `SAAS_ENABLED=true`, and forward webhooks with the Stripe CLI:

```sh
stripe listen --api-key "$STRIPE_SECRET" --forward-to http://localhost:8000/stripe/webhook
```

Use the signing secret it prints as `STRIPE_WEBHOOK_SECRET`. Test card: `4242 4242 4242 4242`. Tests never call Stripe:
`Tests\Support\FakeStripe` replaces its HTTP client (`enableSaas()` in `tests/Pest.php`).
