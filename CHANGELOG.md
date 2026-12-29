# Changelog

All notable changes to Plain Week are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and this project adheres to
[Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [0.4.17] - 2026-12-29

### Fixed

- **The next one starts with its subtasks unchecked.** Making a done task repeat, or changing the repeat it has, no
  longer copies the subtasks you had checked to the ones that follow. The done one keeps them. AI agents get the same
  through the MCP server.

## [0.4.16] - 2026-12-28

### Fixed

- **A done task stays done when you make it repeat.** Giving it a repeat, or changing the one it has, no longer reopens
  it. Counting from "Completion", the next one comes from the day you did it: a haircut done on 28 December, every 21
  days, comes back on 18 January. AI agents get the same through the MCP server.

## [0.4.15] - 2026-12-28

### Added

- **Repeat a task a number of days after you complete it.** A daily repeat can now count from "Completion" instead of the
  scheduled date: a haircut every 21 days planned for 19 December and done on the 28th comes back on 18 January. The
  repeat picker has a new "Counting from" choice and shows the next date before you apply it. New daily repeats start on
  "Completion"; the ones you already have do not change. Weekly and monthly repeats always follow the calendar.
    - Completing the task tells you when the next one is, with an "Undo".
    - The dates that would follow show as translucent rows. They unlock one at a time, as you complete the previous one,
      and move with the day you complete it.
    - "Move unfinished tasks to today" also moves the one you missed, since nothing else comes until you do it. Repeats on
      scheduled dates still stay where they are.
    - AI agents can create and read these repeats through the MCP server, and notifications, the calendar feed and Google
      Calendar follow the real next date.
    - App versions from before this one, native apps included, show these tasks as a plain repeat on fixed dates until
      they update. Completing or changing one date works there; changes to the repeat itself are refused.

## [0.4.14] - 2026-12-21

### Changed

- **"Plain Week on your phone" offers the native apps.** The install card now leads with the App Store button (Google
  Play shown as coming soon) and keeps the browser install (QR code and steps) below as the alternative. On a
  self-hosted instance it tells you to choose your own server in the app and enter this instance's address.

## [0.4.13] - 2026-12-21

### Added

- **The landing card shows the mobile apps.** A new "Also on your phone" block links to the iOS app on the App Store
  and shows Google Play as coming soon while the Android app is in review.

## [0.4.12] - 2026-12-16

### Changed

- **The arrow keys move the cursor like `h` / `l`.** `←` / `→` now go to the previous / next day, and Shift+`←` /
  Shift+`→` change the week, like `H` / `L` (mirrored in right-to-left languages). Plain arrows no longer change the
  week.

## [0.4.11] - 2026-12-14

### Fixed

- **Signing in with Google, Apple or single sign-on now keeps you signed in.** The "remember me" cookie these logins
  set was refused for accounts without a password, so the browser was signed out as soon as its session expired,
  after two hours without a request. Browsers already signed in this way stay signed in, with no new sign-in needed.
  Setting or changing your password no longer voids "remember me" in the browser you do it from.
- **Web sessions last 7 days.** A browser stays signed in for 7 days without using the app (was two hours), even
  without "Remember me", and every visit renews it. Self-hosters can change it with `SESSION_LIFETIME` (minutes); if
  your `.env` still sets `SESSION_LIFETIME=120` (copied from an older `.env.example`), remove it or set `10080`.

## [0.4.10] - 2026-12-11

### Fixed

- **Background jobs no longer fail with "database is locked".** The web server, the scheduler and the queue worker
  share the SQLite file; it now runs in WAL mode and transactions take the write lock when they begin, so a job waits
  for the lock instead of failing, being run twice and ending in `failed_jobs`. An existing database switches on the
  first start, with nothing to do. `DB_JOURNAL_MODE` and `DB_TRANSACTION_MODE` override the defaults (`wal`,
  `IMMEDIATE`; set `delete` on a network share). Back up with SQLite's online backup, not a copy of `database.sqlite`
  alone (see docs/self-hosting.md#backups).
- **An agent's expired or revoked token no longer logs an error.** It still gets the `401` (with `WWW-Authenticate`)
  that makes it refresh, without a stack trace in the logs for each request. A token signed with another key (the key
  pair changed) and other OAuth errors are still logged.

## [0.4.9] - 2026-12-08

### Changed

- **Adding a task on a phone closes the row.** On a touch screen, Enter in a new-task row creates the task and closes
  the row, so the keyboard goes away instead of asking for another task. The new task is highlighted for a moment and
  a notice ("Task added", in the iOS or Android look) offers "Open", which opens the task. Desktop keeps typing in the
  next empty row. On phones and tablets toasts now sit at the bottom center, clear of the home indicator.

## [0.4.8] - 2026-12-03

### Changed

- **Settings › Billing on the web shows plans bought in the App Store or Google Play.** It shows the store, the
  renewal or end date (or a failed renewal) and links to the store's subscriptions page, where the plan is managed.
  "Upgrade to lifetime" is no longer offered over a store plan.
- **Settings › Billing points out a store subscription that keeps renewing.** Next to a lifetime (web or store), a
  Stripe subscription or a longer store subscription, it says the Google Play or App Store subscription still charges,
  with a link to cancel it there. "Manage in Google Play" now opens that subscription's own page, the store links open
  in a new tab, and a store lifetime shows when it was bought when the store says (App Store).
- **Deleting the account cancels its Google Play subscription.** A Play subscription that still renews stops renewing
  (no refund, the paid period runs out) before the account is deleted, from Settings › Profile and `DELETE /api/v1/me`.
  When Google can't be reached the account is kept so the user can retry; the API then answers `503` with
  `code: store_unavailable`. The delete dialog says the Play subscription will be cancelled, and warns an App Store
  subscriber that Apple's subscription keeps renewing, with a link to cancel it. The Play service account needs the
  **Manage orders and subscriptions** permission. See docs/saas.md#deleting-the-account.
- The Coolify template lists `GOOGLE_PLAY_PACKAGE_NAME`, `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` and
  `GOOGLE_PLAY_RTDN_TOKEN` (empty; only the hosted service uses them).

## [0.4.7] - 2026-12-02

### Added

- **Sign in with Google and Sign in with Apple on the web.** The login and sign-up pages (and so the page the apps'
  browser sign-in opens) offer "Continue with Google" and "Continue with Apple", signing into the same account as the
  apps' native sign-in, so accounts created in the app with Apple or Google can now use the web. Accounts are matched
  like in the apps (linked account, then verified email, else a new account while sign-up is open); two-factor goes
  through the usual challenge, and a password-less account confirms with the same button before sensitive settings or
  deleting itself. Configure Google with `GOOGLE_LOGIN_CLIENT_ID` and `GOOGLE_LOGIN_CLIENT_SECRET` (its own web OAuth
  client, redirect URI `APP_URL/auth/google/callback`), and Apple with `APPLE_WEB_CLIENT_ID`, `APPLE_TEAM_ID`,
  `APPLE_KEY_ID` and `APPLE_PRIVATE_KEY` (return URL `APP_URL/auth/apple/callback`); each is off until all of its values
  are set. Both work in SaaS mode. See docs/self-hosting.md#sign-in-with-google-and-apple.

## [0.4.6] - 2026-12-01

### Added

- **Free accounts (SaaS mode).** An account without a plan now opens the planner and syncs, on the web and in the
  native apps: `/` no longer redirects to `/plans`, and `/sync/*` and `/api/v1/sync/*` no longer answer `402`. A free
  account may create up to 5 new tasks per ISO week (Monday to Sunday in its time zone; a new series counts as one
  task, exception rows and tombstones do not, and tasks made before signing up, a guest's tasks pushed by the first
  sync, never count). New tasks over the limit are listed in the push response's `limited` and not stored, while
  edits, completions and deletes always pass. The shared `account` prop and `GET /api/v1/me` gain
  `account.free: { weeklyLimit, createdThisWeek, resetsAt }`. Google Calendar, the ICS feed and the MCP server stay
  paid.
- **Free accounts in the web planner (SaaS mode).** Before a new task is made (the new-task row, Duplicate) the
  planner estimates the week's count locally, offline too: the 6th task is kept as a draft and a limit sheet offers
  the plans (Monthly preselected, Weekly, Lifetime) with "Not now". The draft becomes a task once the account has a
  plan, or when the limit comes back the next week. Tasks the server still refuses over the limit stay on the device,
  held back from sync until the account has a plan or the week starts over. The account menu offers "Choose a plan",
  and Settings › Billing shows "Free plan" with the week's count. Guests and self-hosted instances never see a limit.
- **Web Push for every account (SaaS mode).** Free accounts can open Settings › Notifications, subscribe a browser and
  get their reminders.
- **Notifications prompt.** The first time a signed-in user gives a task a time, on an instance with Web Push, the
  planner asks "Remind you before «task»?": "Remind me" turns notifications on for this device, "Not now" is remembered
  on this device.
- **Monthly plan (SaaS mode).** A third plan next to Weekly and Lifetime: the same Stripe subscription on the price
  with the lookup key `plainweek_monthly` (`STRIPE_PRICE_MONTHLY`). The paywall, the landing card and Settings › Billing
  offer it only once that price exists in Stripe, so nothing changes until it is created. `account.plan` (web and
  `GET /api/v1/me`) can now be `monthly`.
- **One-time Lifetime offer (SaaS mode).** The first "Continue free" of an account on the paywall shows the Lifetime
  offer ("Pay once and forget about it") before the planner, once per account: `POST /billing/lifetime-offer/seen`
  sets the new nullable `users.lifetime_offer_seen_at`.
- **Celebration after paying (SaaS mode).** Back from a successful payment, the planner shows "It's yours, {name}!"
  with the plan now active, instead of a toast. Also once the paywall's "Confirming your payment…" polling ends.
- **Google Play purchases (SaaS mode).** The Android app reports a purchase to `POST /api/v1/billing/google-play`; the
  server verifies it with the Google Play Developer API (a service account: `GOOGLE_PLAY_SERVICE_ACCOUNT_JSON` or
  `GOOGLE_PLAY_SERVICE_ACCOUNT_PATH`, `GOOGLE_PLAY_PACKAGE_NAME`), acknowledges it and stores it in the new
  `store_purchases` table. Real-time developer notifications from a Pub/Sub push subscription
  (`POST /google-play/rtdn?token=…`, `GOOGLE_PLAY_RTDN_TOKEN`) keep it current: renewals, cancellations, expiries,
  refunds. An active Play subscription or lifetime gives access everywhere (`account.plan` on the web and
  `GET /api/v1/me`) and lifts the free tier. See docs/saas.md, "Google Play".
- **App Store purchases (SaaS mode).** The iOS app reports its StoreKit 2 transactions to
  `POST /api/v1/billing/app-store` (one, or several on a restore). They are verified offline against Apple's root
  certificate, bundled in the repository (chain, signature, bundle id `APP_STORE_BUNDLE_ID`, Production or Sandbox with
  `APP_STORE_SANDBOX`), and stored in `store_purchases` next to Google Play; a purchase linked to another account is
  refused (`409`). App Store Server Notifications v2 at `POST /webhooks/app-store` keep renewals, expirations, refunds
  and revocations current. An active App Store subscription or lifetime gives access everywhere and lifts the free
  tier. See docs/saas.md, "App Store".
- **Sign in with Apple and Google from the apps.** `POST /api/v1/auth/native` takes the ID token the app got from Sign
  in with Apple or Google Sign-In, verifies it against the provider's keys, finds, links (by verified email) or creates
  the account, and returns the same OAuth tokens as the browser flow. `GET /api/v1/auth/providers` tells the app which
  buttons to show. Configure the allowed app ids with `APPLE_CLIENT_IDS` (the official iOS app by default) and
  `GOOGLE_CLIENT_IDS` (off by default).
- **Delete the account from the apps.** `DELETE /api/v1/me` deletes the account like Settings › Profile, with a native
  app's token only (AI agents can't).
- **Email prefill.** `/oauth/authorize?...&login_hint=<email>` fills in the email on the login and sign-up pages.

### Changed

- **Plans and sign-up read like the apps (SaaS mode).** The plan choice is "Your week, without limits" with the tasks
  already saved: Monthly first and preselected ("Save 38 %"), then Weekly, the benefits, a button with the price and
  period ("Subscribe for €7.99 a month"), how it renews, and a visible "Continue free" (5 tasks a week) back to the
  planner. The sign-up card is "Save your week" with "N tasks ready to save", and neither card counts steps any more.
  The landing card recommends Monthly with Weekly next to it, no longer offers Lifetime (it is only offered after
  declining them), and says what a free account gets; its copy and FAQ no longer say sync is paid only. A plan picked
  on the landing card opens the plan choice once the new account reaches the planner.
- **New prices on plainweek.eu.** Weekly €2.99, Monthly €7.99 (recommended) and Lifetime €49.99 (the
  one-time offer). Prices are Stripe configuration (the `plainweek_*` lookup keys), not code: other SaaS instances
  show whatever their own Stripe prices say.
- A `402` from the sync endpoints (an older server) only pauses sync (grey dot) instead of sending the planner to
  `/plans`.
- **Settings › Agents & apps says only AI agents are paid (SaaS mode).** Without a plan, the alert now reads "AI agents
  need a paid plan" and says apps work on the free plan with up to 5 new tasks a week, instead of saying agents and
  apps both need a plan. With the MCP server off the page shows no plan alert.
- The terms of service describe the Monthly plan and cancelling any subscription.
- **Smart input reads weekdays, today/tomorrow and 12-hour times, at the start or the end.** A new task's text now
  understands "today"/"hoy", "tomorrow"/"mañana", "the day after tomorrow"/"pasado mañana" and weekdays
  ("thursday"/"thu", "jueves"/"jue", the next one on or after today), times like `4pm`, `4:30 p.m.`, `16h` and
  `16h30` next to `17:30`, and the words that lead them ("on", "for", "el", "para el", "at", "a las 9"). Dates and
  times are read at the end of the text too, not only at the start: "Dentista jueves 16:00" is "Dentista" on Thursday
  at 16:00. A day word that belongs to the sentence ("por la mañana", "every Monday"), a duration ("Estudiar 2h") or a
  name ("Lunch with Dom") stays as text.

### Fixed

- **Signing up inside an app's authorization returns to the app (SaaS mode).** A new account, or one without a plan,
  that logs in or signs up on `/oauth/authorize` now gets the consent card and goes back to the app with a code instead
  of the paywall. The consent card used to replace the shared account summary, which made the page sync, get a
  `402` and leave for `/plans`.
- Deleting an account in SaaS mode now cancels its running Stripe subscription, instead of leaving it charging.

## [0.4.5] - 2026-11-30

### Added

- **Label names over MCP.** AI agents now know the names you gave your task colors in Settings › Labels:
  `get_profile` lists every color with its label name (or its default name), and every task the tools return carries
  its `label` next to its `color`. So "put this in Personal" picks the right color, and reads say "Personal" instead
  of "cornflower".

## [0.4.4] - 2026-11-26

### Added

- **Calendar feed (ICS).** Each account can turn on a private `.ics` subscription URL
  (`/calendar/<token>.ics`) for Apple Calendar, Outlook and other calendar apps: the same events as the Google Calendar
  sync (dated tasks from 30 days ago on, recurring occurrences from 7 days ago to 60 days ahead, notes and a link to
  the task), refreshed every 15 minutes. A new URL can be made at any time, which stops the old one. It needs nothing
  configured on self-hosted instances; in SaaS mode it needs a plan. A new **Calendar feed** card in Settings ›
  Integrations turns it on and off, copies the URL, opens it in the calendar app (`webcal://`), makes a new URL and
  says how to subscribe from each app. Settings › Integrations is now always there; the Google Calendar card shows only
  when the instance has its keys.

## [0.4.3] - 2026-11-26

### Added

- **Log in with your identity provider (OIDC).** Self-hosted instances can let users log in with an existing account at
  an OpenID Connect IdP (Pocket ID, Authentik, Keycloak...) by setting `OIDC_ISSUER`, `OIDC_CLIENT_ID` and
  `OIDC_CLIENT_SECRET` (redirect URI `APP_URL/auth/oidc/callback`); `OIDC_LABEL` sets the button text. Existing accounts
  are linked by email only when the IdP has verified it, new accounts are created while sign-up is open, and two-factor
  still applies. Accounts created this way have no password: they confirm sensitive settings by logging in at the IdP
  again, and can set a password in Settings › Security. `OIDC_ONLY=true` makes the IdP the only way in, and
  `OIDC_ENABLED=false` turns it off (off by default in SaaS mode). See docs/self-hosting.md.
- **Color labels.** Each task color can now carry a name. A new **Settings › Labels** page names each color (for
  example Pink → "Deep work"): it shows the `#tag` each name gives, saves as you type, offline, refuses a name another
  label or color already has, and can reset a custom name to the color name. The color pickers (task menu and task
  dialog) name each color after its label.
- **`#label` in a new task.** Type `#` and a label anywhere in a new task's title ("Gym #pink now") to give it that
  color; the color id always works (`#green`), and so does a renamed label's name (`#deep-work`). Only the first label
  applies, and a `#word` that names no label stays in the text. While typing, the row marks the date, time and label it
  recognized in place, previews them in small chips under the row, and suggests labels as you type `#` (↑ ↓ to move,
  Enter or Tab to pick, Esc to close).

### Changed

- **Sync format 3.** Label names are stored on the device and synced with the account (`labels` on push and pull, in a
  new `task_labels` table). Clients and native apps on an older sync format keep working and never see labels; an
  updated client pulls everything once to pick them up. Guests keep their names locally and push them when they sign
  in, and exports include them.

## [0.4.2] - 2026-11-20

### Added

- **Today button.** When the planner shows another week, a "Today" pill next to the week number brings you back to the
  current week (same as pressing `t`). On phones, opening the planner (or going back to the current week) scrolls
  straight to today instead of starting on Monday.

## [0.4.1] - 2026-11-20

### Added

- **Translations.** Every text of the app can now be translated. Plain Week still ships in English, and self-hosted
  instances can add languages or reword English by dropping one JSON file per language into
  `/app/storage/translations` (`TRANSLATIONS_PATH`); the server's messages, emails and push notifications use the same
  files. The app follows the browser's language, and when the instance offers more than English, **Settings ›
  Preferences** has a Language picker that applies to all your devices. Translations keep working offline.
  `APP_LOCALE` sets the language for browsers that ask for none the instance offers.
- **Close sign-up on private instances.** `REGISTRATION_ENABLED=false` turns off sign-up: the sign-up page answers `404`,
  the login page has no "Sign up" link and the planner's "Sync your week" leads to the login page. Existing users log in
  and reset their password as before. A fresh instance with no users stays open until its first account is created.
- **A ⋮ button on task rows on touch screens.** It opens the task menu (colors, Tomorrow, Next week, Someday,
  Duplicate, Delete) that a right click opens on desktop.

### Changed

- **Moving tasks on a phone is easier** ([#85](https://github.com/victor-falcon/plain-week/issues/85)). Press and
  hold a task and it lifts at once; then move it, however long you held it. A long press no longer opens the task
  menu instead, and a little jitter while holding no longer turns the press into a scroll.

- **"Install mobile app" moved to the account menu.** It now sits right below "Send feedback" in the account menu
  (signed in or not) instead of in the planner header, which keeps the header for the week. It still shows the QR code
  of your Plain Week, and is left out on touch screens and on `localhost`.

## [0.4.0] - 2026-11-20

### Added

- **MCP connector: let AI agents manage your planner.** Plain Week is now an MCP server at `/mcp`, so an AI agent such
  as Claude can read and manage your planner. Agents can do what you do in the planner: read a range of days, Someday,
  one task or a search; create tasks in batches, edit, check off, change subtasks, move, duplicate, repeat, delete and
  restore them, move unfinished tasks to today, and export or import a backup. Their changes are made on the server
  and reach your browsers on their next sync.
- **Settings › Agents & apps.** The new settings page walks you through each client: add Plain Week to claude.ai or
  Claude Desktop as a custom connector and approve it on a Plain Week page (OAuth), or create a personal token for
  Claude Code and other headless agents; an "Apps" tab has the API URL, the Bearer header and the OAuth metadata. It
  lists your tokens and the agents and apps you connected, with when each was last used, so you can revoke them, and the
  agent activity log: what agents changed in your planner, newest first, with the agent, the time and a short summary
  such as "Created 3 tasks on Mon 23 Nov". Entries are kept for 90 days.
- **API for native apps.** `GET /api/v1/me` (the account and its plan, so an app can show the paywall) and
  `POST /api/v1/sync/push` + `GET /api/v1/sync/pull`, the exact web sync contract (`X-Sync-Format` and `X-Timezone`
  included) for Bearer tokens; in SaaS mode a planless account gets `402`. Apps use the same tokens as agents: they
  sign in with OAuth 2.1 and PKCE (redirecting to a loopback address or a `plainweek://` URL), or you paste a personal
  token. There is no email-and-password login for apps. Groundwork for the desktop and mobile apps (#98); the rate
  limits, the raw sync strings and the API tests build on #99 by @tuuuniSnowfield.
- **AI agents, announced.** The landing page shows what an AI agent can do with your planner, with an FAQ item, and
  signed-in users see a one-time "New" card that leads to Settings › Agents & apps (or to the plans without one).
- **Availability.** On plainweek.eu the connector and the app API need a paid plan. Self-hosted they are on by default,
  and the Docker image creates the key pair that signs tokens in its storage volume. `MCP_ENABLED=false` removes only
  `/mcp`: OAuth (`/oauth/*`, the `.well-known/oauth-*` metadata and client registration), the app API and Settings ›
  Agents & apps (without its MCP part) stay.

### Changed

- **Settings is a plain full-screen page.** The collapsible sidebar and the header bar around Settings are gone. A
  "Back to planner" button sits at the top and another at the end of the page, the sections are a column on desktop
  and a row that scrolls sideways on phones, and Send feedback, Repository, Documentation and Log out moved to the
  footer.

### Fixed

- **Rate-limited sync.** `/sync/push` and `/sync/pull` (and the API's) allow 120 requests a minute per account
  instead of being unlimited.

## [0.3.19] - 2026-11-19

### Security

- **PHP 8.5.13.** The Docker image pins FrankenPHP to the exact `php8.5.13` release, the 19 November PHP security
  release that fixes several critical bugs, among them a PHP-FPM request smuggling flaw (CVE-2026-129289).

## [0.3.18] - 2026-11-17

### Changed

- **The week fills the window.** On desktop the week takes all the room below the header, with no empty space under
  it, and picks its grid from the window's shape: Monday to Friday over the weekend and Someday on wide windows, four
  columns on near square ones, three on tall ones. Each day's ruled lines run to the bottom of its cell (click them to
  add a task, drop a task on them to put it last), and a day with more tasks than fit scrolls on its own.

## [0.3.17] - 2026-11-12

### Fixed

- **Evenly padded task pills.** A colored task pill has more room at its sides and a radius that fits its height, so a
  title that wraps no longer sits tight against the rounded corners, and a one-line pill stays a capsule.

## [0.3.16] - 2026-11-11

### Changed

- **Wider weekdays, wrapping titles.** Task titles wrap up to three lines instead of being cut off with "…"; the
  weekend and Someday move below Monday to Friday (Saturday, Sunday, then Someday as one list) so the weekdays get
  wider columns on desktop.

## [0.3.15] - 2026-11-08

### Added

- **Type a date first.** A new task that starts with a date in "DD MMM" form ("31 Dec Gym", "5 ene. Dentist") is
  created on that day, the next one to come, with the date taken out of the text, like a leading time. Months can be
  English or Spanish, short or full, and date and time combine in either order ("31 Dec 17:30 Gym"). A toast says
  where the task went when it leaves the list you typed in. The onboarding demo has a task that shows it.

### Changed

- **Deploy on release.** Once a release image is published, CI restarts the Coolify service so it pulls the new
  `latest`, when the `COOLIFY_URL`, `COOLIFY_TOKEN` and `COOLIFY_SERVICE_UUID` secrets are set. The self-hosting guide
  now notes that a plain Coolify restart keeps the cached image.

## [0.3.14] - 2026-11-07

### Added

- **Launch code and sold-out founder code.** A featured promotion code that is not free (e.g. `EARLY75`, 75% off) now
  gives Lifetime its "Launch −75%" badge on the landing card and the plan choice by itself, so the automatic launch
  coupon can be removed. The new `SAAS_SOLD_OUT_PROMOTION_CODE` (e.g. `FOUNDER20`) keeps a used-up code on the landing
  card's Lifetime plan, struck through with a "Sold out" badge and "Free for our first founders.", never copyable.

## [0.3.13] - 2026-11-06

### Added

- **Install the mobile app.** On desktop, "Install mobile app" in the header shows a QR code of your Plain Week and the
  steps to add it to your phone's home screen on iPhone (Safari) and Android (Chrome), where it opens like an app and
  works offline. It also shows up once by itself on your first visit from a computer.
- **Founder code on the landing.** While the promotion code in `SAAS_FEATURED_PROMOTION_CODE` (e.g. `FOUNDER20`) can
  still be used, the landing card shows Lifetime at its price with the code (free for the first founders, "Use code
  FOUNDER20"), the code copyable, and the plan choice after sign-up comes with the code already typed in and applied. Stripe is asked at most
  every 10 minutes, so once the code is used up, expired or deactivated the landing goes back to the usual prices on
  its own. How many uses are left is never shown.

## [0.3.12] - 2026-11-03

### Fixed

- **No more gaps in Someday.** Someday is now a single list, shown on desktop as three columns filled top to bottom and
  then left to right; empty rows always come after the last task, on phones too. Dragging anywhere in Someday
  reorders that one list, and `j` / `k` walk it across the columns. Existing tasks keep their order (column 1, then 2,
  then 3) with nothing to migrate, but they are re-flowed over the three columns: a column is no longer a group of
  its own.

## [0.3.11] - 2026-11-03

### Added

- **Clickable links in tasks.** Web links (`https://…`, `http://…`, `www.…`) in a task's title or notes open in a new
  tab. In the task dialog they show as links until you click elsewhere in the text to edit it; in the week, a click
  on a link in a task opens the link instead of the task.
- **GitHub releases from tags.** Pushing a `vX.Y.Z` tag now also publishes its GitHub release, with that version's
  CHANGELOG section as the notes.

## [0.3.10] - 2026-11-03

### Added

- **A promo video.** `video/` is a Remotion project that tells Plain Week's story in about 35 seconds with pieces of
  the real UI (fast entry, the task dialog, drag and drop, repeats, offline, dark mode, self-hosting), over a
  soundtrack synthesized from code. It renders a landscape and a square MP4 and a short loop GIF; see
  `video/README.md`.

### Changed

- **Done Someday tasks are archived when their week is over.** A Someday task you complete stays there, ticked, for
  the rest of that week, and is gone from the following weeks; browse back to that week and it is still there, done.
  Nothing is deleted: undoing the task brings it back.
- **A README for first-time visitors.** It opens with a short pitch, the promo loop and three ways to get started
  (plainweek.eu with no sign-up, one `docker run` line, the Coolify template), links to machine translations in eight
  languages through zdoc.app, and points to GitHub Discussions for ideas and feedback. Development and self-hosting
  details moved further down.
- **A GitHub social preview.** `bun scripts/marketing-images.ts` also renders `docs/images/social-preview.png`
  (1280×640), with a crop of the real week view, for the repository's social preview.

### Fixed

- **Legacy time zone aliases.** A time zone a browser reports as a legacy alias, such as `Asia/Calcutta`, is stored
  again under its canonical name (`Asia/Kolkata`), even on servers whose tzdata no longer ships the alias, so its
  notifications and calendar events use the right local time. UTC offsets and abbreviations are still ignored. The
  PHP `intl` extension is now a declared requirement (the Docker image already has it).

## [0.3.9] - 2026-11-02

### Added

- **A welcome note on plainweek.eu.** The first time an account gets a plan (weekly or lifetime), it gets one short,
  plain email from Víctor, in Spanish or English, asking what you used to plan your week before and what made you try
  Plain Week. Replying reaches him directly. Self-hosted instances never send it.

### Fixed

- **Email from Coolify and Docker Compose.** The Coolify template and `deploy/docker-compose.yml` now pass the SMTP
  settings (`MAIL_HOST`, `MAIL_PORT`, `MAIL_USERNAME`, `MAIL_PASSWORD`, `MAIL_SCHEME`, `MAIL_FROM_ADDRESS`,
  `MAIL_FROM_NAME`), so an instance can actually send verification and password reset emails. The self-hosting guide
  has an example with Resend.

## [0.3.8] - 2026-11-02

### Added

- **Send feedback.** The account menu (also for guests in the planner) and the settings sidebar have a "Send feedback"
  link. On plainweek.eu it opens an email to the contact address (`SAAS_CONTACT_EMAIL`); on a self-hosted instance it
  opens the project's GitHub Discussions.
- **"How did you hear about Plain Week?"** The sign-up card on plainweek.eu asks, optionally, where you found Plain
  Week (X, Substack, Reddit, Hacker News, a friend or other). Self-hosted instances don't ask.
- **Account language.** New accounts remember whether their browser prefers Spanish or English, for emails in that
  language later on.

### Changed

- **README.** It now says plainly that Plain Week is free and open source with every feature, and points to
  [plainweek.eu](https://plainweek.eu) for anyone who'd rather not run a server. Sync there is a paid plan.

## [0.3.7] - 2026-10-31

### Changed

- **One morning notification for the whole day.** At your morning time you now get a single notification listing the
  day's tasks that have no time and aren't done yet ("3 tasks today: Buy bread · Call mom · Gym"), instead of one per
  task. With a single task it still shows that task and opens it. Phones that are asleep at that time now have four
  hours to receive it instead of one, so it no longer gets lost; reminders before timed tasks are unchanged.

## [0.3.6] - 2026-10-30

### Changed

- **Morning notifications are for tasks without a time.** At your morning time (08:00 by default, in your time zone)
  you get one notification for each task of the day that has no time and isn't done yet. A task with a time no longer
  gets one in the morning: its reminder 5 minutes before it starts is enough.
- **Longer Google Calendar events for timed tasks.** A task with a time now becomes a 20-minute event in Google
  Calendar instead of a 15-minute one. Events already in the calendar get the new length on the next sync (at the
  latest the daily one), except those dated more than 30 days ago.

## [0.3.5] - 2026-10-29

### Fixed

- **Room between the time and a colored task.** A colored task with a time (or a repeat icon) no longer sits flush
  against it: a small gap now separates them.

## [0.3.4] - 2026-10-28

### Changed

- **A quieter weekend.** Saturday and Sunday headers use softer grey text and a lighter rule, so the weekend stands
  apart from the work week at a glance. When today falls on the weekend it keeps its usual highlight.

## [0.3.3] - 2026-10-27

### Fixed

- **Push notifications on Android.** They are sent with high urgency, so they arrive on time while the phone is idle
  instead of only when it wakes up or the app is opened.

## [0.3.2] - 2026-10-26

### Added

- **Google Calendar sync.** Settings › Integrations connects a Google account and creates a "Plain Week" calendar in
  it, where every dated task shows up as an event: all day, or 15 minutes at its time in your time zone, with 🎯 in the
  title (✅ once done), your notes and a link that opens the task. Recurring tasks get one event per occurrence for the
  next 60 days. Edits, moves and deletes follow within seconds of syncing, in the background; changes go one way (Plain
  Week → Google). The page shows when it last synced and the last problem, if any, and asks you to reconnect if Google
  stops accepting the access. Disconnecting deletes that calendar and revokes the access. Self-hosted instances turn it
  on with `GOOGLE_CLIENT_ID` and `GOOGLE_CLIENT_SECRET` (see docs/self-hosting.md); without them it stays hidden. It
  needs the queue worker and scheduler, which the Docker image already runs.
- **Push notifications.** Settings › Notifications turns them on per device: every morning (08:00 by default, at the
  time you choose there, in your time zone) one notification for each task planned that day that isn't done, and one 5
  minutes before a task with a time, recurring ones included. Opening one opens its task. Nothing is sent twice, and
  browsers that unsubscribed are forgotten. On iPhone and iPad they work in the app added to the Home Screen
  (iOS 16.4+). Self-hosted instances turn them on with `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` and `VAPID_SUBJECT` (see
  docs/self-hosting.md); without them they stay off and hidden.
- **Task links.** `/?task=<id>` opens the planner on that task's week with its dialog open, also for a task that only
  arrives with the first sync after the page loads (an unknown task is ignored). Closing the dialog drops `?task=` from
  the address. Calendar events and notifications link here.
- **Your time zone on the server.** Sync requests send the browser's time zone, and the server keeps it on the account
  so scheduled work can happen at your local time. Nothing to set.
- **Background work in the Docker image.** The container now runs the Laravel scheduler and a database queue worker
  next to the server, supervised and stopped together with it (`tini` is PID 1). No configuration needed; `composer dev`
  runs the scheduler too. Without Docker, add the scheduler to cron and run a queue worker (see docs/stack.md).
- **Google and push settings in the Coolify template.** `deploy/coolify/plain-week.yaml` lists `GOOGLE_CLIENT_ID`,
  `GOOGLE_CLIENT_SECRET`, `VAPID_PUBLIC_KEY`, `VAPID_PRIVATE_KEY` and `VAPID_SUBJECT`, empty by default, so they can be
  set from Coolify's Environment Variables. Left empty, both features stay off.

## [0.3.1] - 2026-10-21

### Security

- **PHP 8.5.12.** The Docker image pins FrankenPHP to the exact `php8.5.12` release, which fixes two critical
  remote code execution bugs (GHSA-w8hw-w9fx-j79w and GHSA-6wmf-4rv5-p3rp), so a cached base image can't keep
  shipping the vulnerable build.

## [0.3.0] - 2026-10-17

### Added

- **Unfinished tasks move to today.** When the planner opens and when the day changes, tasks from earlier days that
  are not done move to the end of today, in the order they had, subtasks included. Recurring and Someday tasks stay
  where they are. On by default; turn it off in the new Settings › Preferences page (stored per device; guests always
  get it).

### Changed

- **Enter opens a task; `o` is gone.** Enter opens the task under the cursor (or the mouse) and starts typing on an
  empty row, under the mouse too. Both rows hint `⏎`; `a` and `i` still start a new task.
- **A quieter keyboard cursor.** The cursor's row gets a faint full-row tint and a 2px bar on its start edge (mirrored
  in RTL) instead of a rounded box with a ring; a focused task shows the same bar. Mouse hover shows only the hint.

### Removed

- **The "? Keyboard shortcuts" button at the end of the planner.** The account menu item and the `?` key open the
  shortcuts dialog.

### Fixed

- **The planner moves on to the new day without a reload.** It used to stay on yesterday after midnight when the laptop
  had slept or the tab never became hidden. It now also checks the date on focus, on wake, when coming back online and
  every 30 seconds, and if the current week was on screen it follows into the new week.
- **Sync heals by itself.** A failed sync is retried on its own, with exponential backoff and jitter (2 s up to 5 min,
  honouring `Retry-After`), and at once when the device comes back online, the window gets focus or the tab is shown
  again. Server hiccups read as "Syncing…" and only turn red once they have lasted 2 minutes; "Retry sync" still runs at
  once and resets the backoff. A `402` still pauses sync until the plan changes.
- **A bad connection never makes anything hang.** Every sync request gives up after 20 s (it used to be 30 s, and a
  stuck request could hold the cross-tab sync lock), logout waits at most 10 s for pending changes before asking about
  them, and Settings › Data waits at most 3 s for a fresh sync. A retry while offline no longer flashes the dot green.
  The periodic pull only runs while the tab is visible.

## [0.2.0] - 2026-10-16

### Added

- **Keyboard shortcuts for the whole planner, vim style.** A keyboard cursor over the tasks (`h` / `j` / `k` / `l`,
  arrows, `g g` / `G`, Esc), task actions on it (`o` / Enter open, `x` / Space done, `J` / `K` reorder, `<` / `>`
  previous / next day, `w` next week, `s` Someday, `y` duplicate, `d d` / Delete delete, `m` menu, `a` / `i` new task),
  weeks (`H` / `L`, ← / →, `t`), `u` undo, `,` settings and a `?` dialog listing them all (also in the account menu).
  Mirrored in RTL, never while typing, with a dialog open or while dragging, and hidden from mouse users.
- **Key hints for mouse and trackpad users.** Hovering a task shows `o`, an empty row `a`; the header tooltips show
  `t`, `H` / `←` and `L` / `→`; the task menu and the task dialog's More menu show each item's key (which also picks
  the item while the menu is open); a quiet "? Keyboard shortcuts" button sits at the end of the planner. All read
  from the shortcut list, and never shown on touch screens. With no keyboard cursor, `o` and `a` act on the row under
  the mouse.
- **Task dialog keys.** With focus in the dialog but not in a text field: `d` date, `t` time, `r` repeat, `c` color,
  `m` More, `e` title, `n` notes, `a` add a subtask, `x` done, `>` next day, `w` next week, `s` Someday, `y`
  duplicate, Delete delete, Esc close. They show in the toolbar tooltips and in a "Task dialog" group of the `?`
  dialog. The date pickers open on the task's day, so the arrow keys pick a day at once.
- **`h` / `l` remember the row in each day.** Going back to a day puts the cursor on the row it left there.

### Changed

- **The "current week" shortcut is lowercase `t`.** Shortcuts are case-sensitive now; Shift+T no longer goes to the
  current week.

## [0.1.1] - 2026-10-16

### Changed

- **Landing self-hosting block.** "Prefer your own server?" drops the `docker run` command and the GitHub link and
  keeps a single "Self-hosting guide →" link to the self-hosting docs, opening in a new tab.

## [0.1.0] - 2026-10-16

### Added

- **SaaS mode (`SAAS_ENABLED`, off by default).** For the hosted service: accounts need a paid plan to sync, a Weekly
  subscription or a one-time Lifetime purchase (with an optional launch coupon), paid through Stripe Checkout with
  Stripe Tax (Laravel Cashier). An account without a plan sees a paywall and the sync API answers `402`; the client
  then stops syncing, keeps its local data and shows the paywall. Adds Settings › Billing (plan, renewal, Stripe
  portal, upgrade to lifetime), Terms of Service and Privacy Policy pages, Stripe webhooks (refunds revoke lifetime)
  and `php artisan plainweek:grant-lifetime`. Self-hosted instances are unchanged: free accounts, no billing, and the
  new routes are `404`. See [docs/saas.md](docs/saas.md).
- **Promotion codes (SaaS mode).** The plan choice has a "Have a code?" field: a code created in the Stripe Dashboard
  is checked for the chosen plan, shows the price it gives and replaces the launch coupon at Checkout. A 100% code on
  Lifetime makes a no-cost order (no card) that grants lifetime like a paid one.

- **Landing card (SaaS mode).** A guest's first visit shows a floating card over the planner (a bottom sheet on
  phones): what Plain Week is, product shots, the Weekly and Lifetime prices from Stripe (with the launch discount),
  self-hosting and a FAQ. "Start now" (or Esc) closes it for good on that device, "Log in" opens the log in card, and a
  plan picked there is preselected on the plan choice after signing up. Self-hosted instances never show it. The
  prices come from the new public `GET /billing/prices`.

### Changed

- **Sync status dot and "Sync your week".** The account avatar always shows a sync status dot at its corner: green
  synced, pulsing indigo syncing (no pulse with reduced motion), amber offline, red error (with "Retry sync" in the
  menu) and grey when a SaaS plan ended. Guests get a "Sync your week" pill to sign-up, with Log in in a small menu.

- **Log in, sign up and the plan choice float over the planner.** `/login`, `/register`, the password reset pages,
  email verification, two-factor and password confirmation are now floating cards over the dimmed planner (a bottom
  sheet on phones) instead of separate pages; closing one (close button or Esc) goes back to the planner. Sign-up asks
  for the password once (it can be shown). In SaaS mode sign-up is step 1 of 2 and `/plans` is step 2: Lifetime or
  Weekly as radio cards, the amount due today and "Continue to payment".

### Fixed

- **Logging out leaves nothing behind and shows the demo again.** Logout wipes every local table and flag, so the
  planner starts over like a first-time guest with the demo tasks. When sync finds the session gone (`401`, or a `419`
  confirmed by a `401`) or a guest page finds a signed-out user's data, the device is wiped the same way instead of
  keeping it visible, asking first if some changes never synced. Other open tabs reload into the guest state. A guest's own tasks are never wiped.

## [0.0.6] - 2026-10-16

### Added

- **Link previews.** Every page carries Open Graph and X/Twitter card tags (title, description, a 1200×630 image), so a
  shared link shows a card. URLs come from `APP_URL`, so self-hosted instances point at themselves; `APP_NOINDEX` only
  affects robots, not the previews.

### Changed

- **README.** A header image (light and dark), badges, a shorter pitch and a feature list that matches the current
  app, with fresh screenshots of the new logo, today's tint, the repeat options, the context menu and Settings › Data.
  The marketing images and the screenshots are generated by scripts (`bun scripts/marketing-images.ts`,
  `bun scripts/screenshots.ts`).
- **New logo: a single line drawing "pw".** One thick continuous line with round ends writes a lowercase "pw", the p's
  stem dropping below the baseline. It replaces the seven bars in the sidebar and on the auth pages. The browser tab
  shows it in white on a black rounded tile, and the installed app icons in white on black over a faint grid.

## [0.0.5] - 2026-10-16

### Changed

- **Today stands out.** Today's day, header and rows, now sits on a soft accent tint with rounded top corners, so it is
  easy to spot at a glance. Its weekday label is a touch darker to keep its contrast on the tint.

### Fixed

- In dark mode, hovering a task no longer draws a gray box behind it.

## [0.0.4] - 2026-10-15

### Added

- **Repeat every N days.** The repeat picker has a "Daily" option with a number of days from 1 to 365 ("Every day",
  "Every 21 days"), counted from the task's date. Like the other rules it can end on a date, and single occurrences can
  be changed, moved or deleted, or the rule changed for this and all future occurrences. Export and import carry it.

### Changed

- **New logo, favicon and app icons.** The Laravel starter-kit mark is replaced by Plain Week's own: seven bars for the
  days of the week, Monday to Friday in ink and the weekend in indigo. It shows in the sidebar, the auth pages, the
  browser tab (with a dark variant) and the installed app icons.
- **Narrower task context menu.** Its nine color swatches sit in two rows of five and four, like the task dialog's color
  picker, so the menu is as wide as that grid instead of one long row.
- Sync requests send `X-Sync-Format: 2`. Clients without it (v0.0.3 and older) receive "every N days" series as
  deleted, since they cannot show them, and cannot overwrite them; after updating, a client pulls everything once to
  get them back.

## [0.0.3] - 2026-10-15

### Added

- **Guest onboarding.** A first-time guest finds a few demo tasks in the current week that show how the planner works.
  They stay on the device: the untouched ones are dropped when the guest creates an account or logs in, the ones the
  guest changed are kept and synced. They never come back once seeded.
- **Export and import** in Settings › Data (registered users). "Export data" downloads all your tasks, recurring ones
  included, as a JSON backup (`plain-week-export-YYYY-MM-DD.json`). "Import data…" previews a backup and adds its tasks
  next to the ones you have, leaving those unchanged. Both run in the browser on your local data; imported tasks sync
  like any other change.
- **Docker image.** `ghcr.io/victor-falcon/plain-week` (amd64 and arm64): one FrankenPHP container on port 8080 running
  as a non-root user, with SQLite on the `/app/storage` volume. It migrates on start, refuses to start without a valid
  `APP_KEY` and trusts the reverse proxy's forwarded headers. CI publishes `X.Y.Z`, `X.Y` and `latest` on release tags
  and `edge` on `main`.
- **Coolify one-click template** (`deploy/coolify/plain-week.yaml`), a `docker-compose.yml` example and a self-hosting
  guide (`docs/self-hosting.md`).
- **`APP_NOINDEX`.** When `true`, every response carries `X-Robots-Tag: noindex, nofollow`, the page has a robots meta
  tag and `/robots.txt` disallows all crawlers.

### Changed

- `/robots.txt` is served by the app instead of a static file (same content unless `APP_NOINDEX` is on).
- The guest "save your tasks" button uses a cloud upload icon instead of a download icon.

## [0.0.2] - 2026-10-15

### Added

- **Recurring tasks.** Repeat a task weekly on any weekdays or monthly on a day (the last day in shorter months), with
  an optional end date, from the new Repeat button in the task dialog. Recurring tasks show a repeat icon with the rule
  in a tooltip. Changing one asks "Only this task" or "This and all future" (once per dialog for typing), and so does
  changing its repeat from any but the first occurrence ("Only this task" starts a series of its own); completing or
  moving one only ever affects that one.
- **Undo for quick moves.** Tomorrow, Next week and Someday, from the context menu or the task dialog, say where the
  task went ("Moved to Tue 13 Oct.") with an Undo.
- **Recurring tasks: sync.** Tasks carry `recurrence`, `series_id` and `occurrence_date`, validated and synced by the
  server so recurring tasks and their per-day changes reach every device.
- **Task context menu.** Right click a task (or press Shift+F10 / the context menu key on it) to change its color, move
  it to tomorrow, next week or Someday, duplicate it or delete it with undo. On touch screens, press and hold still to
  open it; press, hold and move still drags the task.

## [0.0.1] - 2026-10-15

The first release: a minimal, offline-first weekly planner you can use as a guest or with an account that syncs
between devices.

### Added

- **Week view.** Monday to Friday side by side, Saturday stacked over Sunday, and three Someday columns below for
  everything without a date. ISO week number in the header, today highlighted, a single-column layout on phones.
- **Fast task entry.** Type in any empty row and press Enter to keep going. A leading time becomes the task's time
  ("17:30 Gym"); timed tasks are listed first in their day.
- **Complete and reopen tasks** from the row's check button.
- **Task dialog.** Edit the title, date (calendar), time, color (nine colors), plain-text notes and subtasks. Move a
  task to tomorrow, next week or Someday, duplicate it, or delete it with undo. Everything saves as you type.
- **Drag and drop.** Reorder tasks within a day, move them across days and Someday columns, or drop them on the screen
  edges to move them to the previous or next week. Works with mouse, touch (long press) and keyboard.
- **Keyboard shortcuts.** ← / → for the previous and next week (mirrored in RTL), T for the current week; clicking the
  title also returns to today.
- **Offline-first.** Tasks live in the browser (IndexedDB). The app renders and every action applies instantly without
  waiting for the network.
- **Installable PWA.** A service worker keeps the app shell available offline after the first visit, with an "Update
  available" prompt on new deploys.
- **Accounts and sync.** Use it as a guest with no account. Register to sync between devices: guest work is uploaded,
  changes sync in the background (last write wins), and logging out wipes the local copy. Login, registration, password
  reset, optional email verification, two-factor authentication and passkeys via Laravel Fortify.
- **Look and feel.** shadcn/ui (radix-luma, stone, Inter), light and dark mode, RTL support.
- **Self-hostable.** A plain Laravel 13 app with SQLite and no external services; email verification never blocks the
  app, so an instance without mail works.
- **Documentation** for contributors and coding agents in `docs/` and `AGENTS.md`.

[Unreleased]: https://github.com/victor-falcon/plain-week/compare/v0.4.17...HEAD
[0.4.17]: https://github.com/victor-falcon/plain-week/compare/v0.4.16...v0.4.17
[0.4.16]: https://github.com/victor-falcon/plain-week/compare/v0.4.15...v0.4.16
[0.4.15]: https://github.com/victor-falcon/plain-week/compare/v0.4.14...v0.4.15
[0.4.14]: https://github.com/victor-falcon/plain-week/compare/v0.4.13...v0.4.14
[0.4.13]: https://github.com/victor-falcon/plain-week/compare/v0.4.12...v0.4.13
[0.4.12]: https://github.com/victor-falcon/plain-week/compare/v0.4.11...v0.4.12
[0.4.11]: https://github.com/victor-falcon/plain-week/compare/v0.4.10...v0.4.11
[0.4.10]: https://github.com/victor-falcon/plain-week/compare/v0.4.9...v0.4.10
[0.4.9]: https://github.com/victor-falcon/plain-week/compare/v0.4.8...v0.4.9
[0.4.8]: https://github.com/victor-falcon/plain-week/compare/v0.4.7...v0.4.8
[0.4.7]: https://github.com/victor-falcon/plain-week/compare/v0.4.6...v0.4.7
[0.4.6]: https://github.com/victor-falcon/plain-week/compare/v0.4.5...v0.4.6
[0.4.5]: https://github.com/victor-falcon/plain-week/compare/v0.4.4...v0.4.5
[0.4.4]: https://github.com/victor-falcon/plain-week/compare/v0.4.3...v0.4.4
[0.4.3]: https://github.com/victor-falcon/plain-week/compare/v0.4.2...v0.4.3
[0.4.2]: https://github.com/victor-falcon/plain-week/compare/v0.4.1...v0.4.2
[0.4.1]: https://github.com/victor-falcon/plain-week/compare/v0.4.0...v0.4.1
[0.4.0]: https://github.com/victor-falcon/plain-week/compare/v0.3.19...v0.4.0
[0.3.19]: https://github.com/victor-falcon/plain-week/compare/v0.3.18...v0.3.19
[0.3.18]: https://github.com/victor-falcon/plain-week/compare/v0.3.17...v0.3.18
[0.3.17]: https://github.com/victor-falcon/plain-week/compare/v0.3.16...v0.3.17
[0.3.16]: https://github.com/victor-falcon/plain-week/compare/v0.3.15...v0.3.16
[0.3.15]: https://github.com/victor-falcon/plain-week/compare/v0.3.14...v0.3.15
[0.3.14]: https://github.com/victor-falcon/plain-week/compare/v0.3.13...v0.3.14
[0.3.13]: https://github.com/victor-falcon/plain-week/compare/v0.3.12...v0.3.13
[0.3.12]: https://github.com/victor-falcon/plain-week/compare/v0.3.11...v0.3.12
[0.3.11]: https://github.com/victor-falcon/plain-week/compare/v0.3.10...v0.3.11
[0.3.10]: https://github.com/victor-falcon/plain-week/compare/v0.3.9...v0.3.10
[0.3.9]: https://github.com/victor-falcon/plain-week/compare/v0.3.8...v0.3.9
[0.3.8]: https://github.com/victor-falcon/plain-week/compare/v0.3.7...v0.3.8
[0.3.7]: https://github.com/victor-falcon/plain-week/compare/v0.3.6...v0.3.7
[0.3.6]: https://github.com/victor-falcon/plain-week/compare/v0.3.5...v0.3.6
[0.3.5]: https://github.com/victor-falcon/plain-week/compare/v0.3.4...v0.3.5
[0.3.4]: https://github.com/victor-falcon/plain-week/compare/v0.3.3...v0.3.4
[0.3.3]: https://github.com/victor-falcon/plain-week/compare/v0.3.2...v0.3.3
[0.3.2]: https://github.com/victor-falcon/plain-week/compare/v0.3.1...v0.3.2
[0.3.1]: https://github.com/victor-falcon/plain-week/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/victor-falcon/plain-week/compare/v0.2.0...v0.3.0
[0.2.0]: https://github.com/victor-falcon/plain-week/compare/v0.1.1...v0.2.0
[0.1.1]: https://github.com/victor-falcon/plain-week/compare/v0.1.0...v0.1.1
[0.1.0]: https://github.com/victor-falcon/plain-week/compare/v0.0.6...v0.1.0
[0.0.6]: https://github.com/victor-falcon/plain-week/compare/v0.0.5...v0.0.6
[0.0.5]: https://github.com/victor-falcon/plain-week/compare/v0.0.4...v0.0.5
[0.0.4]: https://github.com/victor-falcon/plain-week/compare/v0.0.3...v0.0.4
[0.0.3]: https://github.com/victor-falcon/plain-week/compare/v0.0.2...v0.0.3
[0.0.2]: https://github.com/victor-falcon/plain-week/compare/v0.0.1...v0.0.2
[0.0.1]: https://github.com/victor-falcon/plain-week/releases/tag/v0.0.1
