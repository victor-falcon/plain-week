# Visual style

Plain Week's look comes entirely from the shadcn preset `b3E9gactBi`. From Tweek we copy layout, measurements,
behaviour and the nine task colors, never its palette, fonts, logo or copy.

## The preset

Configured in `components.json` and `resources/css/app.css`:

| Setting      | Value                                                                                                      |
| ------------ | ---------------------------------------------------------------------------------------------------------- |
| Style        | `radix-luma` (Radix primitives via the `radix-ui` package)                                                 |
| Base color   | `stone` (warm neutrals for background, border, muted, accent)                                              |
| Primary      | blue (`--primary: oklch(0.488 0.243 264.376)` in light mode)                                               |
| Sans font    | Inter (`@fontsource-variable/inter`, `--font-sans: 'Inter Variable'`)                                      |
| Heading font | JetBrains Mono (`@fontsource-variable/jetbrains-mono`, `--font-heading`, used by card/dialog/sheet titles) |
| Radius       | `--radius: 0.625rem`; `rounded-sm` to `rounded-4xl` are derived from it (`× 0.6` … `× 2.6`)                |
| Icons        | lucide (`lucide-react`)                                                                                    |
| Menus        | `menuColor: default-translucent`, `menuAccent: subtle`                                                     |
| RTL          | enabled (`"rtl": true`)                                                                                    |

Fonts are bundled with the app (fontsource), so they work offline. Do not add remote font providers.

## Tokens

All colors are CSS variables defined in `:root` (light) and `.dark` (dark) in `resources/css/app.css`, and exposed to
Tailwind in the `@theme inline` block. Use the Tailwind utilities, never raw color values:

| Purpose         | Utilities                                                                              |
| --------------- | -------------------------------------------------------------------------------------- |
| Page            | `bg-background`, `text-foreground`                                                     |
| Surfaces        | `bg-card` / `text-card-foreground`, `bg-popover` / `text-popover-foreground`           |
| Emphasis        | `bg-primary` / `text-primary-foreground`, `bg-secondary` / `text-secondary-foreground` |
| Subtle          | `bg-muted`, `text-muted-foreground`, `bg-accent` / `text-accent-foreground`            |
| Danger          | `bg-destructive`, `text-destructive`                                                   |
| Lines and focus | `border-border`, `border-input`, `ring-ring`                                           |
| Sidebar         | `bg-sidebar`, `text-sidebar-foreground`, `bg-sidebar-accent`, …                        |
| Charts          | `chart-1` … `chart-5`                                                                  |

To change the look, change the tokens, not individual components.

## Dark mode

Dark mode is class based (`@custom-variant dark (&:is(.dark *))`). The user's choice (light, dark, system) is stored by
`resources/js/hooks/use-appearance.tsx` (localStorage + cookie) and applied before first paint by the inline script in
`resources/views/app.blade.php`, so there is no flash. That file also hard-codes the light and dark `--background`
values for the pre-hydration page background; keep them in sync when the tokens change. Use `dark:` variants only when
a token does not already cover the case.

## RTL

The `<html>` element gets `dir="rtl"` when the active locale's language is listed in `config('app.rtl_locales')`
(`ar`, `fa`, `he`, `ur`; `ar-EG` counts as `ar`) and `dir="ltr"` otherwise. `resources/js/app.tsx` reads that attribute and passes it to shadcn's `DirectionProvider`,
which hands the direction to Radix components.

Always use logical utilities so layouts mirror correctly:

| Use                                                  | Instead of                                           |
| ---------------------------------------------------- | ---------------------------------------------------- |
| `ms-*`, `me-*`                                       | `ml-*`, `mr-*`                                       |
| `ps-*`, `pe-*`                                       | `pl-*`, `pr-*`                                       |
| `start-*`, `end-*`                                   | `left-*`, `right-*`                                  |
| `text-start`, `text-end`                             | `text-left`, `text-right`                            |
| `border-s`, `border-e`, `rounded-s-*`, `rounded-e-*` | `border-l`, `border-r`, `rounded-l-*`, `rounded-r-*` |

Use `rtl:` variants (for example `rtl:rotate-180` on directional icons) when a logical utility is not enough.

## Components: shadcn only

- Use existing shadcn components. Add missing ones with `bunx --bun shadcn@latest add <component>` (see
  [stack.md](./stack.md#adding-a-shadcn-component)).
- Compose, don't reinvent: build app components in `resources/js/components/` out of shadcn components and style them
  with tokens and Tailwind classes. Do not hand-roll a primitive that shadcn already provides. The one exception is drag
  and drop (`@dnd-kit`), because shadcn has none.
- The whole app is wrapped in `DirectionProvider` and `TooltipProvider` and renders a single `<AppToaster />`
  (`resources/js/app.tsx`; Sonner, bottom right, bottom center below `lg`, clear of the home indicator through
  `env(safe-area-inset-bottom)`; it also turns Laravel flash toasts into Sonner toasts). Don't add more providers or
  toasters per page.
- Keep app behaviour out of `resources/js/components/ui/*` so components can be re-added with the CLI; put wrappers in
  `resources/js/components/` (see `app-toaster.tsx`).

### Inventory

Installed in `resources/js/components/ui/` and where they are used:

| Component                                                     | Used in                                                                                |
| ------------------------------------------------------------- | -------------------------------------------------------------------------------------- |
| `button`                                                      | Everywhere: planner header, task rows, task dialog toolbar, auth and settings pages    |
| `input`                                                       | Empty task rows (`new-task-row.tsx`), subtasks, time picker, auth and settings forms   |
| `textarea`                                                    | Task dialog title and notes                                                            |
| `checkbox`                                                    | Subtasks, "Remember me" on login                                                       |
| `dialog`                                                      | Task dialog, shortcuts dialog, `FloatingCard`; account deletion, passkeys, 2FA setup   |
| `kbd`                                                         | Shortcuts dialog keys and every key hint (`ShortcutHint`): rows, tooltips, menus       |
| `radio-group`                                                 | Plan choice (`/plans`)                                                                 |
| `accordion`                                                   | Landing card FAQ                                                                       |
| `alert-dialog`                                                | Scope prompt (`scope-prompt.tsx`), import preview (Settings › Data), Google disconnect |
| `progress`                                                    | Import progress (Settings › Data)                                                      |
| `popover`                                                     | Task dialog date, time, repeat and color pickers; `#label` suggestions (new-task row)  |
| `calendar`                                                    | Task dialog date picker, repeat end date                                               |
| `toggle-group` (+ `toggle`)                                   | Task color picker, repeat picker (kind, counting from and weekdays)                    |
| `select`                                                      | Repeat picker (day of the month)                                                       |
| `input`                                                       | Repeat picker ("every N days"), settings forms                                         |
| `dropdown-menu`                                               | Task dialog "More" menu, planner account menu                                          |
| `context-menu`                                                | Task row context menu (`task-context-menu.tsx`)                                        |
| `tooltip`                                                     | Planner header buttons, account button, task dialog toolbar (`toolbar-tooltip.tsx`)    |
| `sonner`                                                      | `AppToaster`; planner code calls `toast` from the `sonner` package                     |
| `avatar`                                                      | Account button, user info                                                              |
| `direction`                                                   | `app.tsx` (RTL)                                                                        |
| `alert`, `card`, `label`, `spinner`, `input-otp`, `separator` | Auth cards and settings pages (from the Laravel starter kit)                           |
| `skeleton`                                                    | Landing card prices while loading                                                      |
| `sidebar`, `sheet`, `navigation-menu`, `breadcrumb`           | Installed, not used (left from the starter kit app shell)                              |
| `badge`                                                       | Launch discount, "Needs reconnecting", new-task row preview chips                      |
| `switch`                                                      | Settings › Preferences ("Move unfinished tasks to today")                              |
| `tabs`                                                        | Settings › Agents & apps (setup snippets per client)                                   |
| `collapsible`                                                 | "How to subscribe" on the calendar feed card                                           |
| `command` (+ `input-group`)                                   | `#label` suggestions (`smart-title.tsx`); `input-group`: the calendar feed URL         |

`icon.tsx` and `placeholder-pattern.tsx` in the same folder are starter kit helpers, not shadcn components.

### Patterns

- **Icon buttons.** `Button variant="ghost"` with `size="icon"`/`"icon-sm"`, `rounded-full`, an `aria-label`, and a
  `Tooltip` with the same text (for example the planner header and the task dialog toolbar). The header's previous and
  next buttons are 40px (`size-10`) and filled (`bg-foreground text-background`); the account button is 40px and round.
- **Popovers.** `Popover` + `PopoverTrigger asChild` around a toolbar `Button`, content aligned to the trigger's start
  (`align="start"`); the trigger is filled while open (`aria-expanded:bg-foreground aria-expanded:text-background`).
  Selecting a value writes to the local database at once.
- **Dialogs.** `Dialog` + `DialogContent` with an `sr-only` `DialogTitle`. Edits save as they happen (no save button);
  focus goes to the dialog on open and back to the originating row on close (`onCloseAutoFocus`).
- **Context menus.** `ContextMenu` with `ContextMenuTrigger asChild` around the element (see
  [Task context menu](#task-context-menu)). The component takes the subject and one callback prop per action, so the
  caller decides what each action does; items are `ContextMenuItem` with a trailing icon (`ms-auto`, directional icons
  `rtl:rotate-180`), the destructive one last after a separator with `variant="destructive"`.
- **Toasts.** `toast()` from `sonner`. Destructive actions do not ask for confirmation: they act and offer an "Undo"
  action in the toast (delete, drop on an edge zone, quick moves: "Moved to Tue 13 Oct."). Write failures use
  `toast.error`. Toasts stay clickable over a modal dialog (`AppToaster` gives them `pointer-events-auto`), and a click
  on one does not close the task dialog. A toast in a platform's own look is a `toast.custom` built from shadcn pieces
  (`components/planner/task-added-toast.tsx`); `lib/platform.ts` says which platform.
- **Scope prompt.** The one question the planner asks: on a recurring task, an `AlertDialog` with "Only this task" /
  "This and all future" (and Cancel). It is a choice, not a confirmation; see
  [Recurring tasks](#recurring-tasks).
- **Drag and drop.** dnd-kit (`PlannerDnd`, `useSortable` per row); visuals are in [Planner layout](#planner-layout) and
  behaviour in [architecture.md](./architecture.md#drag-and-drop).
- **Responsive.** One breakpoint matters: `lg` (1024px) switches between the desktop grid and the stacked mobile
  layout; `sm` (640px) is used inside the dialog. Mouse-only affordances (show on hover) use `pointer-fine:`.

### Building a new component

1. Search the shadcn registry first (<https://ui.shadcn.com/docs/components>) and the inventory above. If a component
   fits, use it.
2. Missing? `bunx --bun shadcn@latest add <component>`; check the generated imports and do not overwrite existing files.
3. Compose it in `resources/js/components/` (planner pieces in `components/planner/`); keep `components/ui/` untouched.
4. Style with tokens only (`bg-background`, `text-muted-foreground`, `border-border`, `bg-task-*` through
   `TASK_COLOR_STYLES`, …), never raw colors, and with logical classes (`ms-`, `pe-`, `start-`, `text-start`, …).
5. Data comes from the live hooks and writes go through the repository in `lib/db/tasks.ts`, never through `fetch`
   (see [architecture.md](./architecture.md#offline-first-permanent-rule)).
6. Accessible by default: labels on icon buttons, keyboard operable, focus visible, works in RTL and dark mode.
7. Test it: a Testing Library test (`*.test.tsx`, happy-dom, real local database) and a headless browser check on a
   phone and a desktop viewport, light and dark (see [stack.md](./stack.md#testing)).
8. Update this document (measurements, inventory, patterns) in the same pull request.

## Floating card

`resources/js/components/floating-card.tsx`: the card that floats over the planner for log in, sign up, the password
pages, the plan choice and the landing card. It is a shadcn `Dialog` that is always open while mounted;
a page renders it and leaving the page closes it.

```tsx
<FloatingCard
    title="Welcome back" // the heading; names the dialog
    description="Log in to sync your week." // optional; describes the dialog
    onClose={closeToPlanner} // optional: close button + Esc; without it the card cannot be dismissed
    onBack={...} // optional: back button at the start of the top bar
    toolbar={<Button variant="link">Log out</Button>} // optional: between the back and close buttons
    icon={<AppLogoIcon className="size-9" />} // optional: above the title
    hideCloseButton // optional: no close button, Esc still calls onClose (the landing card)
    titleClassName="..." // optional: e.g. the landing card's larger heading
    descriptionClassName="..."
>
    {/* the form */}
</FloatingCard>
```

| Part     | Desktop and tablet (≥640px, `sm:`)                                                          | Phone (<640px)                                                                          |
| -------- | ------------------------------------------------------------------------------------------- | --------------------------------------------------------------------------------------- |
| Surface  | Centered, 480px wide, 24px radius, 32px padding, `bg-background`, `shadow-2xl`              | Bottom sheet from 48px below the top, rounded top corners, 20px side padding, slides up |
| Overflow | Scrolls inside, at most the viewport height minus 32px                                      | Scrolls inside the sheet                                                                |
| Overlay  | The dialog's translucent dark overlay over the planner                                      | Same                                                                                    |
| Top bar  | 36px round `secondary` icon buttons: Back (`rtl:rotate-180`) at the start, Close at the end | Same                                                                                    |
| Title    | `text-3xl font-bold tracking-tight` (Inter), description `text-muted-foreground`            | Same                                                                                    |

Focus moves into the card (the first field when it has `autoFocus`) and stays there; Esc closes it when `onClose` is
set; a click outside never does, so a half-filled form is not lost.

The auth cards build on it with `components/auth/auth-form.tsx`: `AuthField` (label row with an optional aside such as
"Forgot it?", the input, the error), `authInputClass` (44px inputs), `AuthSubmit` (the 48px `bg-foreground` pill),
`AuthFootnote`, `AuthStatus` and `closeToPlanner()`.

### Auth cards over the planner

The planner is a persistent Inertia layout (`layouts/planner-layout.tsx`, chosen in `app.tsx`) for the `planner`,
`auth/*` and `billing/plans` pages: the planner page renders nothing on top, the others render their `FloatingCard`.
Moving between `/`, `/login`, `/register` and `/plans` keeps the planner mounted (same week, no reload), and every page
keeps its own URL, so Fortify redirects, validation errors and the intended URL work as before. Closing a card visits
`/`, replacing the card's history entry. Password confirmation is the exception: it is reached from Settings ›
Security, so its card floats over the [settings layout](#settings-layout) and closing it opens Settings › Profile.

| Page               | Top bar                 | Copy and fields                                                                                                                                                                                                                                                                                                        |
| ------------------ | ----------------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| `/register`        | Back, Close             | Logo, "Save your week" ("Create your account" self-hosted), "Create your account so you don't lose it and have it on every device.", "N tasks ready to save" (SaaS, with tasks on the device), name, email, password (asked once), Continue ("Create account" self-hosted), log in link, Terms and Privacy line (SaaS) |
| `/login`           | Logo, Close             | "Welcome back", passkey, email, password with "Forgot it?", Remember me (on), Log in, "No account yet? Sync your week" ("Sign up" self-hosted)                                                                                                                                                                         |
| `/forgot-password` | Back (to log in), Close | Email, "Email reset link"                                                                                                                                                                                                                                                                                              |
| `/reset-password`  | Close                   | Email (read only), new password and confirmation                                                                                                                                                                                                                                                                       |
| `/plans` (SaaS)    | Log out                 | "Your week, without limits", "Your N tasks are already saved. Choose how to continue.", Monthly ("Save 38 %") and Weekly as `RadioGroup` cards, three check-marked benefits, "Have a code?" field, "Subscribe for €7.99 a month", the renewal line, "Continue free" with "5 tasks a week", legal links                 |

The plan cards show the prices `GET /plans` formats from Stripe, like the native apps' plans step: Monthly first,
selected by default, with "per month" and a "Save 38 %" `Badge` (computed from the two prices; only when its price exists in Stripe: without it, and
for a Monthly picked on the landing card, Weekly is selected), then Weekly with "per week". Lifetime is not offered
here (a 'lifetime' left in `sessionStorage` by an older landing card is ignored). The selected card has a 2px
`border-foreground`. Under the cards, three benefits with a `Check` icon (unlimited tasks; sync between devices; Google
Calendar, AI agents and apps). The `AuthSubmit` pill names the price and the period ("Subscribe for €7.99 a month",
"Subscribe for €2.99 a week", "Buy for €49.99"; "Continue" when a code makes it free) and a line under it says how it
renews ("Renews every month until you cancel it in Settings › Billing.", "One payment. No renewals."). "Have a code?" (a
link button) reveals a promotion code `Input` with an outline "Apply" button; a valid code shows "PWFRIENDS26 applied:
€3.99 today." and the button takes that price, an invalid one an inline error (see
[saas.md](./saas.md#promotion-codes)). "Continue free" (a ghost button with "5 tasks a week" under it) goes to the
planner as a free account; the first time an account presses it, the [Lifetime offer card](#lifetime-offer-card)
opens instead. The card has no close button and Esc does nothing: the ways out are a plan, "Continue free" or "Log out".

### Lifetime offer card

`components/billing/lifetime-offer-card.tsx`, rendered by `/plans` in place of the plan choice on an account's first
"Continue free" (`lifetimeOfferSeen` false; see [saas.md](./saas.md#product-rules)). A default 480px `FloatingCard`
with no close button (like the plan choice), titled "Pay once and forget about it":

| Part        | Content and style                                                                                                         |
| ----------- | ------------------------------------------------------------------------------------------------------------------------- |
| Top bar     | A "One-time payment" `bg-foreground` `Badge`                                                                              |
| Description | "Before you continue free: Lifetime, no subscription and no 5-tasks-a-week limit. Costs about the same as 6 months…"      |
| Price       | The Lifetime price from the `plans` prop, centered, `text-5xl font-bold`, then "once" in `text-muted-foreground`          |
| Actions     | "Buy for €49.99" (`AuthSubmit`, focused on open; Lifetime checkout), "One payment. No renewals.", "Continue free" (ghost) |
| Footer      | Legal links                                                                                                               |

### OAuth consent card

`/oauth/authorize` (`pages/oauth/authorize.tsx`), where an AI agent's OAuth flow (claude.ai, Claude Desktop) sends the
user, is a `FloatingCard` over the planner like the auth cards (same persistent layout). A guest logs in first and
comes back to it. It cannot be dismissed: the choice is Approve or Deny.

| Part    | Content                                                                                                                                                                                      |
| ------- | -------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Top bar | Logo                                                                                                                                                                                         |
| Title   | "Connect Claude to Plain Week?" (the name the client registered with)                                                                                                                        |
| Text    | "Claude will be able to see, add, change and delete the tasks in your planner, as me@example.com."                                                                                           |
| Actions | Approve: the 48px `AuthSubmit` pill; Deny: a 48px ghost pill under it. A `Spinner` on the one pressed, both off                                                                              |
| Notice  | A `bg-muted` rounded box: "Approving sends you back to **claude.ai**. Only approve if that is the app you are connecting." (the redirect URI's host, so a look-alike name gives itself away) |
| Footer  | "You can disconnect it at any time in Settings › Agents & apps."                                                                                                                             |

Both buttons are plain HTML form posts, not Inertia visits: the answer is a redirect to the other site.

### Landing card

`components/landing/landing-card.tsx`, rendered by the planner page in SaaS mode for guests until they press "Start
now" (or Esc), remembered per device in `localStorage` (`plain-week.landing-dismissed`, `lib/landing.ts`); "About Plain
Week" in the guest menu shows it again until the next load. Never shown to signed-in users or on a self-hosted instance. It is a
`FloatingCard` 520px wide (36px padding, `gap-6`) without a close button:

| Part          | Content and style                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    |
| ------------- | ---------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Top bar       | 40px logo + "Plain Week" (`font-heading text-xl font-extrabold`) at the start, "Open source" (GitHub) at the end                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| Heading       | "A minimal weekly planner that feels like paper." 44px bold, `tracking-[-0.04em]` (34px on phones); the description under a 1px border, 18px                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                         |
| Actions       | "Log in" (2px `border-foreground` outline pill, opens `/login`) and "Start now" (`bg-foreground` pill, focused on open), both 48px; "Try it in your browser, no account needed. Free account: 5 new tasks a week." (the second sentence from `sm` up)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| Product shots | `public/images/landing/{desktop,mobile}-{light,dark}.webp` (from `docs/images`), the theme's pair, on a `bg-muted` 300px panel (240px on phones)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                     |
| AI agents     | Only while the instance has the MCP server on (`mcp.enabled`). A box (`rounded-2xl border-[1.5px]`, 20px padding): a "New" `bg-foreground` `Badge`, "Your AI agent can plan your week", two sentences (connect Claude, ChatGPT or any MCP client; it reads and changes the planner like you do, only once approved, revocable), three example requests as quoted `bg-muted` bubbles (`AgentPrompts`, `components/mcp-announcement/agent-prompts.tsx`, start corner squared) and "Works with Claude, ChatGPT and other MCP clients. Comes with a paid plan." Client names are plain text: no logos or links                                                                                                                                                                                                                                                                                                                                                                                           |
| Why it works  | Four points in two columns (one on phones)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                           |
| Mobile apps   | "Also on your phone", one sentence, then the store buttons (`StoreButtons`, `components/store-buttons.tsx`, `data-test` `landing-app-store` / `landing-google-play`): two 56px buttons (`rounded-xl` like the stores' badges, not pills) side by side (stacked on phones): "Download on the App Store" (`bg-foreground`, Apple logo, opens `APP_STORE_URL` from `lib/project.ts` in a new tab) and "Coming soon to Google Play" (outline, disabled at 70 % opacity so its small line stays readable) while the Android app is in review. The install mobile app card shows the same buttons                                                                                                                                                                                                                                                                                                                                                                                                          |
| Pricing       | "Your week, without limits" and the paid plans' benefits, then the cards with the prices from `GET /billing/prices` (cached in `localStorage` for offline, a `Skeleton` while loading, "Price shown at sign-up" when they cannot be loaded): Monthly, recommended (2px `border-foreground`, a "Save 38 %" `Badge` computed from the prices, `bg-foreground` pill), and Weekly (1.5px border, outline pill) side by side. No Lifetime: it is only offered after declining these (the one-time offer after "Continue free"). Without a Monthly price Weekly is the recommended card and spans its row. Under the cards: "Free with an account: 5 new tasks a week. Demo without an account." While a featured promotion code for Monthly or Weekly is active (`SAAS_FEATURED_PROMOTION_CODE`), its plan shows the price with it, the price without it struck through and "€3.99 with code EARLY50" ("Use code FOUNDER20" when free) with the code as an outline `xs` monospace `Button` that copies it |
| Self-hosting  | Always dark (`.dark` on the block): heading, copy and one "Self-hosting guide →" link to `docs/self-hosting.md` (new tab)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |
| Questions     | Six FAQ items ("Can I use it with Claude or ChatGPT?" only while the MCP server is on), a single collapsible `Accordion` (keyboard: Tab, Enter/Space)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                |
| Footer        | Terms, Privacy, GitHub, Changelog, © year                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            |

"Choose weekly" and "Choose monthly" store the plan in `sessionStorage` and open `/register`. Signing up
lands on the planner, which opens the plan choice (`/plans`) on that plan while the account has no paid plan (and
forgets it otherwise).

### Install mobile app card

`components/install-app/install-app-card.tsx`: how to get Plain Week on a phone, the native apps first and the PWA as
the alternative. "Install mobile app" in the planner's account menu opens it
(`components/install-app/install-app-menu-item.tsx`, `Smartphone` icon): right below Send feedback for users and guests,
and left out on touch screens (`(pointer: coarse)`), where you are already on the phone (`canOfferInstall()`). It also
opens by itself once on a desktop's first visit (a 1024px+ window with a fine pointer, not the installed app;
`isDesktopBrowser()`), for guests and signed-in users alike, except:

- in a page load that showed the landing card or the MCP announcement card (`installAppStore.deferToNextLoad()`): it
  waits for the next visit, so two cards never chain, even when the planner page remounts after a visit to `/login`;
- over a task opened from a `?task=` link;
- on a loopback host (`localhost`, `127.0.0.1`, `::1`; `isReachableFromPhone()`), where the QR code would point the
  phone at itself. The menu item is left out there too.

Closing it (Got it, Esc or the close button) writes `localStorage` `plain-week.install-app-seen` and it no longer
opens by itself on that device; the menu item always opens it. The open state is an external store,
`installAppStore` in `lib/install-app.ts`, rendered by `InstallAppDialog` in `PlannerLayout`. It is a default 480px
`FloatingCard` titled "Plain Week on your phone":

| Part        | Content and style                                                                                                                                                                                                   |
| ----------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Description | "Get the app for your phone, or install it from the browser.", then "Log in on your phone to see the same week." (signed in) or "Without an account, your phone keeps its own planner." (guest)                     |
| Apps        | The landing card's store buttons (`StoreButtons`, `data-test` `install-app-app-store` / `install-app-google-play`): App Store (new tab) and Google Play as coming soon                                              |
| Own server  | Self-hosted only (`saas.enabled` false): "In the app, choose your own server and enter **host**." (`data-test="install-app-self-hosted"`), since the apps connect to plainweek.eu by default                        |
| Browser     | A section: the QR code with "Or install it from the browser" (`h3`, `font-semibold`) and the address next to it, then the steps                                                                                     |
| QR code     | `window.location.origin + '/'`, encoded with `uqr` (ECC M) and drawn as one SVG path with a 4-module quiet zone: 96px, black on a white `rounded-xl` tile with `ring-border` in both themes, so cameras can read it |
| Address     | "Scan the code with your phone's camera, or open **host** in its browser." (the host in `font-semibold text-foreground`, `break-all`)                                                                               |
| Steps       | Two compact columns (an `h4` title, 13px text; side by side from `sm`): iPhone (Safari, Share, Add to Home Screen, Add) and Android (Chrome, ⋮ menu, Install app, Install) with numbered dots                       |
| Action      | "Got it" (`bg-foreground` 48px pill, focused on open) closes it                                                                                                                                                     |

### MCP announcement card

`components/mcp-announcement/mcp-announcement-card.tsx`: a one-time "New" card announcing the MCP connector to
signed-in users (SaaS and self-hosted), only while the instance has the MCP server on (`mcp.enabled`). The planner page
opens it (`mcpAnnouncementStore` in `lib/mcp-announcement.ts`); any close (Not now, Esc, the close button, the primary
button) writes `localStorage` `plain-week.mcp-announcement-seen` and it never opens again on that device.

At most one card opens by itself per page load, in this order (`pages/planner.tsx`):

1. the landing card (guests, SaaS mode): the other two wait for the next load (`deferToNextLoad()` on both stores);
   the [celebration card](#celebration-card) after a payment takes the turn the same way;
2. the MCP announcement (signed in, MCP on, not seen): the install card waits for the next load;
3. the install mobile app card (a desktop's first visit).

None of them opens over a task from a `?task=` link. A guest who saw the landing card and logs in sees the announcement
on their next load. It is a default 480px `FloatingCard` titled "Your AI agent can plan your week":

| Part        | Content and style                                                                                                                                                 |
| ----------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Top bar     | A "New" `bg-foreground` `Badge`, the close button                                                                                                                 |
| Description | Connect Claude, ChatGPT or any MCP client; it reads and changes the planner like you do, only once approved, revocable                                            |
| Requests    | Two example requests as quoted `bg-muted` bubbles (`AgentPrompts`, shared with the landing card)                                                                  |
| Note        | "Set it up in Settings › Agents & apps." or, in SaaS mode without a plan (`account.hasAccess` false), "It comes with the sync plan. Once you have it, set it up…" |
| Actions     | "Not now" (outline pill) and "Connect an agent" to `/settings/agents` (`bg-foreground` pill, focused on open); "See plans" to `/plans` without a plan             |

### Celebration card

`components/billing/celebration-card.tsx`: after a successful payment the planner page floats it once, from the
`celebration` flash (`{ plan }`) the server sets (see [saas.md](./saas.md#product-rules)). It takes the page load's
turn: the MCP announcement and the install card wait for the next load. A centered (`text-center`) default
`FloatingCard`, closed by "Go to my week" or Esc:

| Part        | Content and style                                                                                                                               |
| ----------- | ----------------------------------------------------------------------------------------------------------------------------------------------- |
| Icon        | A `PartyPopper` in an 80px `bg-foreground` circle that zooms in (`animate-in zoom-in-50`, none with reduced motion)                             |
| Title       | "It's yours, {first name}!" ("It's yours!" without a name)                                                                                      |
| Description | "Your Monthly plan is active and your week now syncs with all your devices." (Weekly, Lifetime)                                                 |
| Next step   | Only with Web Push: "NEXT STEP" label, then a `bg-muted` rounded row with a bell: "Add a time to a task and we'll remind you 5 minutes before." |
| Action      | "Go to my week" (`AuthSubmit`, focused on open)                                                                                                 |

### Notifications prompt

`components/planner/push-prompt.tsx`, mounted by the planner layout: the first time a signed-in user saves a task with
a time, on an instance with Web Push, in a browser that can still be asked (see
[architecture.md](./architecture.md#notifications-client)). It waits until the task dialog is closed. A default
`FloatingCard` without a close button (Esc is "Not now"):

| Part        | Content and style                                                                                                         |
| ----------- | ------------------------------------------------------------------------------------------------------------------------- |
| Icon        | A `Bell` in a 48px `bg-muted` circle                                                                                      |
| Title       | "Remind you before «Dentist»?" (`text-2xl`), with the task's text                                                         |
| Description | "5 minutes before every timed task, and a summary every morning. Nothing else."                                           |
| Actions     | "Not now" (outline pill) and "Remind me" (`bg-foreground` pill, focused on open, spinner while subscribing), side by side |

## Planner layout

Built in `resources/js/pages/planner.tsx` from the components in `resources/js/components/planner/`. Measurements
follow Tweek; colors, radius and font come from the tokens.

| Element         | Desktop (≥1024px, `lg:`)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                    | Mobile/tablet (<1024px)                                                                                                                                                                                                                                                                                                                                                       |
| --------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Page            | Exactly the window height (`h-dvh`): the header, then the week grid filling the rest (`flex-1 min-h-0`), no page scroll; 24px side padding (`px-6`), 32px above the grid, 24px below, 24px between columns (`gap-x-6`)                                                                                                                                                                                                                                                                                                                                                                                      | 16px side padding (`px-4`); the page scrolls                                                                                                                                                                                                                                                                                                                                  |
| Header          | "October 2026" `text-4xl font-bold tracking-tighter` + "W42" `text-muted-foreground/50`; 40px round buttons (account, previous, next)                                                                                                                                                                                                                                                                                                                                                                                                                                                                       | Sticky, translucent background; abbreviated title ("Oct 2026", `text-3xl`)                                                                                                                                                                                                                                                                                                    |
| Title           | `text-planner-accent` when the shown week is not the current one; clicking it returns to today                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                              | Same                                                                                                                                                                                                                                                                                                                                                                          |
| Today pill      | Only when another week is shown: "Today" right after the week number, a 32px `outline` pill (`size="sm"`, `rounded-full`) in `planner-accent` (border and text); returns to the current week, tooltip "Current week `t`"                                                                                                                                                                                                                                                                                                                                                                                    | Same; on phones (<640px) the week number hides, the title drops to `text-2xl` and the pill to 28px `text-xs` so they fit next to the buttons. Showing the current week scrolls to today (instant on load and kept there while carried-over or demo tasks land above it, smooth after "Today", `t` or a week key, instant with reduced motion); another week starts at its top |
| Week grid       | Picked by the window's aspect ratio (`week-wide` / `week-square` / `week-tall` variants in `app.css`), rows 32px apart. Wide (≥ 6:5): 5 tracks, Monday to Friday on top, then Saturday under Monday, Sunday under Tuesday and Someday spanning Wednesday to Friday; rows share the height 3:2. Near square (4:5 to 6:5): 4 tracks, Monday to Thursday, then Friday, Saturday, Sunday, Someday; equal rows. Tall (< 4:5): 3 tracks, Monday to Wednesday, Thursday to Saturday, then Sunday and Someday spanning two; equal rows. A row never shrinks below 10–14rem (the page scrolls on very short windows) | One column, days one after another, then Someday (40px apart)                                                                                                                                                                                                                                                                                                                 |
| Day cell        | Fills its grid cell: the header stays at the top, the list below scrolls on its own (thin scrollbar) when its tasks do not fit                                                                                                                                                                                                                                                                                                                                                                                                                                                                              | Grows with its tasks                                                                                                                                                                                                                                                                                                                                                          |
| Day header      | Date (`font-bold tracking-tight`) at the start, weekday (`text-muted-foreground/70`) at the end, `pb-3`, 2px `border-foreground` bottom                                                                                                                                                                                                                                                                                                                                                                                                                                                                     | Same                                                                                                                                                                                                                                                                                                                                                                          |
| Today           | Header text and border `planner-accent`, weekday `planner-accent-muted`; whole cell on a `bg-planner-accent/6` tint (`/10` dark), `rounded-lg`, 10px bleed on every side                                                                                                                                                                                                                                                                                                                                                                                                                                    | Same, `rounded-t-lg`, bleed at the start, end and top                                                                                                                                                                                                                                                                                                                         |
| Weekend         | Saturday and Sunday headers are quieter: date `text-muted-foreground/70`, weekday `/50`, border `border-muted-foreground/25`; today keeps the accent                                                                                                                                                                                                                                                                                                                                                                                                                                                        | Same                                                                                                                                                                                                                                                                                                                                                                          |
| Rows            | Task rows `min-h-row` (42px, `--spacing-row`) and grow as the text wraps; new-task rows `h-row`; 1px `border-border` bottom                                                                                                                                                                                                                                                                                                                                                                                                                                                                                 | Same                                                                                                                                                                                                                                                                                                                                                                          |
| Empty rows      | One empty row after the last task, then ruled lines (`bg-ruled`, every 42px in `border-border`) down to the bottom of the cell; a click on them focuses the empty row, a drop on them appends to the list                                                                                                                                                                                                                                                                                                                                                                                                   | Only the one empty row                                                                                                                                                                                                                                                                                                                                                        |
| Someday         | The last cell, after Sunday (three tracks wide, one or two by window shape): one ruled list; a header like a day's (bold title, 2px `border-foreground` bottom)                                                                                                                                                                                                                                                                                                                                                                                                                                             | One list, then a single empty row                                                                                                                                                                                                                                                                                                                                             |
| Task text       | `text-sm`, wraps up to 3 lines (`line-clamp-3`, `wrap-anywhere`); the full text is in the task dialog                                                                                                                                                                                                                                                                                                                                                                                                                                                                                                       | `text-base`, same wrapping                                                                                                                                                                                                                                                                                                                                                    |
| Complete button | Check icon at the row end, shown on hover or keyboard focus with a mouse (always on touch screens and when done)                                                                                                                                                                                                                                                                                                                                                                                                                                                                                            | Always shown                                                                                                                                                                                                                                                                                                                                                                  |
| More button     | A quiet `EllipsisVertical` button (`icon-sm`, `text-muted-foreground`) after the check, opening the task menu as a dropdown (`TaskMenuButton`); hidden only on desktops without a touch screen (`lg:pointer-fine:not-any-pointer-coarse:hidden`), whose users right click                                                                                                                                                                                                                                                                                                                                   | Same                                                                                                                                                                                                                                                                                                                                                                          |

Row behaviour:

- The empty row is an `Input` that adds a task: Enter creates it and keeps focus in the empty row (now right below
  the new task). On a touch screen below `lg` (`(max-width: 1023px) and (pointer: coarse)`) Enter closes the row
  instead, so the keyboard goes away: the new task is highlighted for 1.2s (`bg-primary/10` and a start-side
  `bg-primary` bar) and a 4s "Task added" notice offers "Open", which scrolls to the task and opens its dialog (a newer
  notice replaces it). On iOS it is a translucent capsule ("Task added", "Monday · Book flights", a check and a primary
  "Open" pill); on Android and any other touch platform a Material snackbar on the inverse surface (`bg-foreground`,
  "Task added to Monday", a text "Open" action) with a 10ms vibration. Leaving the row creates the task without a
  notice. Esc cancels and leaves the list (blurs, also right after an Enter), leaving the row with text also
  creates it. A date and a time at the start or the end of the text become the task's
  ("Dentista jueves 16:00" → Thursday, `16:00`, text "Dentista"; "31 Dec 5pm Gym"; `lib/planner/smart-input.ts`,
  rules in [architecture.md](./architecture.md#smart-input)): "DD MMM", today/tomorrow/the day after and weekdays in
  English or Spanish, `17:30`, `16h` and `4pm`. Both need a word left as the title; an impossible one ("31 Feb Gym",
  "25:00 Gym") stays in the text, and so does one in the middle. A sentence that starts or ends with a date-like phrase
  ("2 may be late", "Gym 31 Dec") is read as a date too; the task can be edited. A task dated away from the
  list it was typed in (Someday included) leaves it with an "Added to Thu 31 Dec" toast and focus stays in the row
  (on a touch screen the "Task added" notice says "Thursday 31 Dec" instead).
- A `#label` anywhere in the text gives the task that label's color and is taken out of the text ("Gym #pink now" →
  pink, "Gym now"); see [Smart title](#smart-title-in-the-new-task-row).
- The row being typed in lifts with `shadow-md`, a background and extra horizontal padding.
- A task row holds sibling `Button`s: the text (click, Enter or Space opens the task through `onOpen(taskId)`, the
  seam for the task dialog; a web link in the text is underlined and a click on it opens the link in a new tab
  instead, since a button cannot hold an anchor), the move button for keyboard drag and drop (hidden until focused) and the complete check.
- The empty row keeps its element as tasks are added above it, so typing goes on without a refocus.
- The keyboard focus ring of a task row spans the whole row (drawn by an `after:` overlay of the text button), not just
  the text.
- Done tasks are `text-muted-foreground` and `line-through`; a colored pill fades to 50 %.
- The text wraps up to three lines. A colored pill is `rounded-xl` (14px) with `px-2.5 py-0.5` and `-my-0.5`: the
  2px vertical padding hangs into the row's padding, so the pill is 28px tall on one line (a capsule, the radius is
  half of it) without growing the row, and the 10px side padding keeps a wrapped block's text clear of its corners (a
  per-line `box-decoration-clone` pill looked choppy and does not combine with `line-clamp`). Uncolored text has no
  pill and keeps a plain `px-1.5`; colored text sits 4px further in on purpose (a pill bleeding outward would cross
  the row's edge). The row aligns to the top (`items-start`, `py-2` on the text button, so a one-line
  row stays 42px), and the time pill, repeat icon, `⏎` hint and check are nudged down to sit on the first line.
- A task with a time shows it first in a small outlined pill (`border-current`, `text-xs`, tabular numbers), and timed
  tasks are listed first in their day, earliest first. A colored text pill keeps a 4px gap (`ms-1`) from the time pill
  or repeat icon before it.

Drag and drop (behaviour in [architecture.md](./architecture.md#drag-and-drop)):

- The dragged task follows the pointer as its pill (wrapped like in its row) on a lifted row (`bg-background`,
  `shadow-lg`, `ring-1 ring-border`, `rounded-md`); the source row stays in place at 40 % opacity.
- Where it will land is a 2px `bg-primary` line between rows. Layers: edge zones (5) < drag overlay (10) < insertion
  line (11) < sticky mobile header (20), so the line shows through the dragged task.
- While dragging, `bg-muted` zones (208px tall, `rounded-e-3xl` / `rounded-s-3xl`, 24px wide on desktop, 16px on
  mobile) sit vertically centered on the start and end screen edges; a hovered zone darkens. Their hit area is the full
  screen height, and 32px wide on mobile so a finger does not have to reach the system back-gesture edge.
- Rows are `select-none` and suppress the iOS callout (`[-webkit-touch-callout:none]`), so a long press neither
  selects text nor shows the system menu. The move button that starts a keyboard drag is visually hidden until it has
  keyboard focus.

### Keyboard shortcuts

The planner is usable from the keyboard alone, vim style. The full list lives in `lib/planner/shortcuts.ts` (id, keys,
label, group), which both the key handler and the shortcuts dialog read; `?` opens that dialog, and so does "Keyboard
shortcuts" in the account menu (the menu item's `?` hint is hidden on touch screens). Behaviour is in
[architecture.md](./architecture.md#keyboard-shortcuts).

- The keyboard cursor sits on one task or on a list's new-task row (`CURSOR_ROW_CLASS`): a full-row `bg-muted/60`
  tint between the row's ruled lines and a 2px `bg-foreground` bar on its start edge (`before:start-0`, so it mirrors
  in RTL). No border, ring or rounding. The bar is also the focus indicator: a task's text button with keyboard focus
  draws the same tint and bar instead of a ring (the `cursor-row` variant in `app.css`); forced-colors mode keeps the
  bar as `Highlight`. Plain mouse hover gets no tint, only the row's key hint. The cursor is hidden until a shortcut
  key is pressed and hides again on any pointer press, so mouse and touch users never see it. While the new-task input is being typed in, the input's own lifted style replaces it.
- The shortcuts dialog is a shadcn `Dialog` (`sm:max-w-2xl`, two columns from `sm`, one on phones, scrolling when
  taller than the screen) with the keys as shadcn `Kbd`s; alternatives are joined by "or", a sequence is two `Kbd`s.
  In RTL it lists the keys that run each action there (`h` under "Next day"). Its last group, "Task dialog", lists
  the keys of the task dialog.

#### Key hints

`ShortcutHint` (`components/planner/shortcut-hint.tsx`) renders the key of an action id from the registry as small
`Kbd`s (`all` for every binding, left to right even in RTL, hidden from screen readers). It renders nothing unless the
device can hover with a fine pointer (`useKeyHints`, `(hover: hover) and (pointer: fine)`), so phones and tablets
never show a hint. Row hints show on hover only while the keyboard cursor is hidden (with the cursor shown, keys act
on its row, which shows the hint). Hints sit only where a key helps:

| Where                              | Hint                                                                                                                                                  |
| ---------------------------------- | ----------------------------------------------------------------------------------------------------------------------------------------------------- |
| Task row (hover, or the cursor's)  | `⏎` at the row's end, before the check; it grows in (`max-w-0` → `max-w-8`, fading in) so it takes no room until shown and never covers the text pill |
| Empty row (hover, or the cursor's) | `⏎` at the row's end, absolutely positioned over the empty input; gone while typing (`a` and `i` also start typing, but the hint shows Enter)         |
| Header tooltips                    | "Current week `t`", "Previous week `H` `Shift ←`", "Next week `L` `Shift →`" (the mirrored keys in RTL)                                               |
| Task menu, More menu               | Each item's key in a `ContextMenuShortcut` / `DropdownMenuShortcut`, before its icon (the empty slot keeps the icon at the end on touch screens)      |
| Task dialog toolbar tooltips       | "Date `d`", "Time `t`", "Delete `Del`", "Repeat `r`", "Color `c`", "More `m`"                                                                         |
| Account menu                       | `?` next to "Keyboard shortcuts" (the menu item and the `?` key are the ways into the dialog)                                                         |

Row hints use `ROW_HINT_KEY_CLASS` (20px caps, a little smaller than the dialog's); tooltips restyle `Kbd` on their own
(`in-data-[slot=tooltip-content]`).

### Smart title in the new-task row

`new-task-row.tsx` with its parts in `smart-title.tsx`; the reading is `parseNewTaskInput` (`lib/planner/smart-input.ts`).

- **Marks in place.** The input's text is transparent (`text-transparent caret-foreground`) and a mirror behind it
  (`aria-hidden`, same padding and font through one shared class string, scrolled with the input by `translateX`)
  draws the text again with the recognized parts marked: date and time `rounded-sm bg-primary/10 text-primary`, a
  `#label` that applies its own pill (`TASK_COLOR_STYLES[color].pill`, `rounded-sm`), the tag still being typed
  underlined (`decoration-2`, solid in the label color once it names one, dotted `decoration-muted-foreground` while it
  does not). Marks have no padding, so the text never shifts against the caret. The selection is a soft
  `bg-primary/25` over the mirror's text.
- **Preview chips.** While the row is focused and something is recognized, outline `Badge`s (`h-6`, `bg-background`,
  `shadow-sm`) float just under the row: the date ("Fri 27 Nov", locale-aware), the time and the label (swatch dot and
  name). Focused and empty, a muted hint takes their place: "Add a day or a time at the start or end, #label
  anywhere". They are `pointer-events-none`, overlay what is below and are the input's `aria-describedby`.
- **Suggestions.** A `#word` at the end of the text (no space after it yet) opens a `Popover` anchored to the field
  (`align="start"`, below the chips) holding a `Command` (`shouldFilter={false}`) of the labels whose name, tag or
  color id starts with what was typed: swatch, name, and the color name muted when the label was renamed. With none:
  "No label called “x”. It will stay as text." Focus never leaves the input: it is the `combobox`
  (`aria-expanded`, `aria-controls`, `aria-activedescendant` follow cmdk's list and highlighted option), ↑ ↓ move,
  Enter or Tab pick (the partial tag becomes `#<tag> `), Esc closes the suggestions (a second Esc cancels the row) and
  a pointer pick keeps focus (`mousedown` is prevented, so the row is not blurred and the task not created). Enter
  with the suggestions closed, or with no match, creates the task.

## Sync status dot

The account button (`components/planner/account-button.tsx`) carries a 14px dot at its top-end corner with a 2.5px
`border-background` ring, always visible for signed-in users. Its tooltip (and the button's label) says what it means:

| State     | Token                      | Tooltip                                                                                   |
| --------- | -------------------------- | ----------------------------------------------------------------------------------------- |
| `idle`    | `bg-sync-synced` (green)   | All changes synced                                                                        |
| `syncing` | `bg-sync-syncing` (indigo) | Syncing… (a pulsing ring, `motion-safe:animate-sync-pulse`, none with reduced motion)     |
| `offline` | `bg-sync-offline` (amber)  | Offline. Changes sync when you are back.                                                  |
| `error`   | `bg-sync-error` (red)      | Some changes could not be synced. Click to retry. (the menu starts with "Retry sync")     |
| `paused`  | `bg-sync-paused` (grey)    | Sync paused. Renew your plan to sync again. (after a `402`; the menu has "Choose a plan") |

A free account (SaaS mode, no plan) syncs, so its dot shows the engine's status like any account; its menu also starts
with "Choose a plan" (to `/plans`).

The `--sync-*` tokens are in `app.css` for light and dark. Guests get a `bg-foreground` pill instead, "Sync your week" with a grey dot, to `/register` (SaaS: then the plan
choice), tooltip "Only on this device. Sync your week across devices.", joined to a chevron that opens a menu with Log in
(and "About Plain Week" in SaaS mode). Phones have no room for the pill next to the title: a 40px round button with a
cloud icon and the grey dot opens the same menu, "Sync your week" first.

### Limit sheet

`components/billing/limit-sheet.tsx`, mounted in the planner layout: a shadcn `Dialog` (`sm:max-w-md`, scrolls inside
the viewport) a free account gets when a new task would go over its weekly limit, or when a push was refused over it
([architecture.md](./architecture.md#free-accounts-libbilling)). Desktop take on the apps' `ob-*-limit` sheet. Never
for guests (no limit: their tasks stay local) and never on a self-hosted instance.

- `DialogTitle` "You've reached 5 tasks this week"; `DialogDescription` "We saved «…» as a draft; it is added when you
  choose a plan or when the free limit comes back on Monday, December 7." (the reset from the summary's `resetsAt`, in
  the browser's time zone). A task the server refused keeps its place on the device: "«…» stays on this device and
  syncs when you choose a plan or when the free limit comes back on …". From Duplicate nothing is kept: only "The free
  limit comes back on …".
- Two stats in `bg-muted` tiles: tasks completed this week (local `done_at` since Monday) and weeks planning (since
  the account was made).
- The plans as a `RadioGroup` of bordered rows (`has-data-checked:border-foreground`): Monthly first and preselected,
  with a `Badge` "Save 38 %" (computed from the Weekly and Monthly prices, left out when it cannot be told), then
  Weekly and Lifetime. Each row: name and "price · note". Prices from `usePlanPrices`; without Monthly in Stripe,
  Weekly is preselected. When the prices cannot be loaded (offline, none cached) a muted line says so and the primary
  button is "See the plans" (to `/plans`).
- `DialogFooter`, stacked: the primary `Button` (`lg`) says the price ("Subscribe for 7,99 € a month", "Buy for
  49,99 €") and starts Checkout (`useCheckout`, a `Spinner` while it leaves); a ghost "Not now" closes it. The
  dialog's close button and Esc do the same. Closing keeps the draft.

## Task dialog

Opened by clicking a task row (or Enter / Space on it); built in `resources/js/components/planner/task-dialog/` and
mounted once by the planner page with the open task id. Layout and behaviour follow Tweek; every surface comes from the
tokens. Every edit is written to the local database as it happens (no save button, nothing waits on the network); Esc or
a click outside closes it.

| Part     | Components                                        | Behaviour                                                                                                                                                                                                                                                                                         |
| -------- | ------------------------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Surface  | `Dialog` (`DialogContent`)                        | `bg-secondary`, `sm:max-w-lg` (512px), the preset's `rounded-4xl`; 64px from the top on desktop, 16px on mobile, full width minus the 16px gutters on phones                                                                                                                                      |
| Date     | `Popover` + `Calendar`                            | "Mon, 12 Oct 2026" ("12 Oct" on phones, plus the year outside the current year) or "Someday"; weeks start on Monday; picking a day moves the task to the end of that day                                                                                                                          |
| Time     | `Popover` + `Input type="time"` + `Button`        | Clock icon, plus the time once set ('HH:mm', 24-hour in storage); "Clear" (or emptying the field) removes it                                                                                                                                                                                      |
| Delete   | `Button` + `Tooltip`, Sonner toast                | Deletes at once and closes; the toast's "Undo" puts back everything the delete changed (an `UndoLog`). No confirmation; a recurring task asks the scope first                                                                                                                                     |
| Repeat   | `Popover` + `ToggleGroup` + `Select` + `Calendar` | Between Delete and Color, like Tweek. See [Recurring tasks](#recurring-tasks)                                                                                                                                                                                                                     |
| Color    | `Popover` + `ToggleGroup` + `Tooltip`             | The icon is a dot of the current color; the nine swatches come from `TASK_COLOR_STYLES`, the current one checked                                                                                                                                                                                  |
| More     | `DropdownMenu` + `Tooltip`                        | Tomorrow (day after the task's date), Next week (+7 days), Someday (end of the list; disabled for a Someday task), Duplicate. For a Someday task, Tomorrow and Next week count from today. Moves show a "Moved to …" toast with Undo                                                              |
| Title    | `Textarea` (`field-sizing-content`)               | `text-2xl`, grows with the text, 1px `border-foreground/30` underline; Enter moves to the notes and pasted line breaks become spaces; an emptied title is put back on blur. Its web links are clickable like the notes'. The check at the end completes the task (done: muted and `line-through`) |
| Notes    | `Textarea` (`LinkedTextField`)                    | Plain text, "Add some extra notes here…". While not edited, text with web links (`http(s)://`, `www.`) shows them underlined and clickable (new tab); a click elsewhere, Enter or `n` edits it again                                                                                              |
| Subtasks | `Checkbox` + `Input` + `Button` per subtask       | Round checkbox, editable text, delete button (shown on hover/focus with a mouse, always on touch); "Add subtask..." adds on Enter and keeps focus, and also adds what was typed when it loses focus or the dialog closes; Enter in a subtask moves to "Add subtask..."                            |

The toolbar stays on one line at every width. Toolbar icon buttons are `ghost` `icon-sm` round buttons with a tooltip on hover (not on focus: focus returns to a
trigger when its popover closes, and an open tooltip would take the next Esc meant for the dialog); the one whose
popover or menu is open is filled (`aria-expanded:bg-foreground aria-expanded:text-background`), like Tweek's active
icon. Opening the dialog focuses the dialog itself, so no tooltip pops up and touch devices do not open the keyboard;
closing it focuses the task's row again, wherever it moved. A tall dialog scrolls inside the viewport.
The dialog is keyboard operable: Tab goes through the toolbar (date, time, delete, repeat, color, more), the title, the
check, the notes and the subtasks; its own keys (the "Task dialog" group of the shortcuts) open the toolbar's popovers
and run its actions while focus is not in a text field, and their tooltips show them. The date and repeat-end
calendars open with focus on the task's day (else today), so the arrow keys move through the days and Enter picks one. Reminders,
rich-text notes and attachments are not part of Plain Week yet.

## Task context menu

Built in `resources/js/components/planner/task-context-menu.tsx` (shadcn `ContextMenu`) and wrapped around every task
row, in the days and in Someday. The row's "more" button (`TaskMenuButton`, shadcn `DropdownMenu`) opens the same items:
both render one `TaskMenuItems` list, given the context menu's or the dropdown's parts. The actions come in as props (`onColorChange`, `onMoveToTomorrow`,
`onMoveToNextWeek`, `onMoveToSomeday`, `onDuplicate`, `onDelete`); `TaskRow` wires them to the shared task actions in
`lib/planner/task-actions.ts`, which the task dialog uses too.

| Part   | Behaviour                                                                                                                                                                                                                                                   |
| ------ | ----------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Colors | The nine swatches in two rows of five and four (`TaskColorSwatch`, as in the dialog's color picker), `menuitemradio` items with the current color checked; the swatch grid sets the menu's width; arrow keys move through it in order, like the other items |
| Moves  | Tomorrow, Next week and Someday, as in the dialog's More menu, with a "Moved to …" toast and Undo; Someday is hidden for a Someday task                                                                                                                     |
| Copy   | Duplicate (toast "Task duplicated."); the copy of a recurring task is a one-off task                                                                                                                                                                        |
| Delete | After a separator, `variant="destructive"` (the translucent preset menu shows it in the accent color); deletes at once with an "Undo" toast                                                                                                                 |
| Keys   | Each action shows its planner key (`>`, `w`, `s`, `y`, `d d`) for mouse users; pressing it while the menu is open picks the item                                                                                                                            |

On a recurring task, a color change and Delete ask the scope first (moves never do: they move only that task).

It opens with a right click, or with Shift+F10 or the context menu key while focus is in the row (anchored to the row's
start corner). A right click never starts a drag (the mouse sensor ignores the right button) and never opens the task
dialog. On a touch screen a long press never opens it, since that press drags the task (below): touch users open the
same items from the row's ⋮ button, which drops the press before the row's drag listeners see it.

## Recurring tasks

Data rules are in [architecture.md](./architecture.md#recurring-tasks-client); this is how they look and behave.

**Rows.** An occurrence or exception of a series shows a small `Repeat` icon (12px, 70 % opacity) between the time pill
and the text, with a tooltip summarising the rule ("Every Mon, Wed", "Every day", "21 days after done", "Monthly on day
31", plus ", until 31 Dec"; `summarizeRecurrence` in `lib/planner/repeat.ts`). Its accessible name gets "(repeats)". An exception whose
series is gone shows no icon. Rows are keyed by `rowKey` (series id and generated date for occurrences and exceptions), so a
row keeps focus when its first change turns the occurrence into an exception row with a new id.

**Projected rows.** A task that [repeats after completion](./architecture.md#repeat-after-completion) has one row to do;
the dates that would follow it show as translucent rows (`ProjectedTaskRow` in `task-row.tsx`, `data-projected`). The
text is `text-foreground/70` and a colored pill is its color at 20 % (`projectedPill` in `task-colors.ts`), which keeps the
text above 4.5:1 on every color, light and dark; fading the whole row would not. The row has no check, move button or menu
and cannot be dragged. Its tooltip, and the end of its accessible name, say "Complete the previous one first", and a
click or Enter opens the pending task's dialog (on a touch screen, which has no tooltips, a toast gives the reason). The keyboard cursor stops on it, but the keys that change a task do
nothing there. A task dropped on it lands next to the real tasks around it, and `J` / `K` step over it.

**Next date toast.** Completing the pending task of such a series, from the row, the dialog or the keyboard, says when it
comes back: "Done. Next: Mon, 18 Jan 2027", with "Undo", which marks it as not done (`toggleDoneWithNext` in
`lib/planner/task-actions.ts`). The toast goes away when the task is un-completed by other means. Other tasks show none,
nor does the last one of a series that ends.

**Repeat picker** (`task-dialog/task-repeat-picker.tsx`). A round toolbar button with the `Repeat` icon, between Delete
and Color; its label is "Repeat" or "Repeat: Every Mon, Wed". Disabled for a Someday task (it cannot repeat). The
popover (320px, `align="end"`) holds a draft that "Apply" writes:

| Part          | Components                       | Behaviour                                                                                                                                                           |
| ------------- | -------------------------------- | ------------------------------------------------------------------------------------------------------------------------------------------------------------------- |
| Kind          | `ToggleGroup type="single"`      | Never / Daily / Weekly / Monthly, outline segments, the selected one filled                                                                                         |
| Every         | `Input type="number"` (1–365)    | "Every N days"; N starts at 2 (or the stored N); out of range, the note "Enter a number of days from 1 to 365." and Apply is disabled                               |
| Counting from | Labelled `ToggleGroup`           | Daily only: "Scheduled date" / "Completion", with a note giving the next date (below). A new daily rule starts on Completion, a stored one on its own choice        |
| Weekdays      | `ToggleGroup type="multiple"`    | Seven localized short names from Monday (`aria-label` the long name); the task's own weekday is always selected (see below)                                         |
| Day           | `Select` (1–31)                  | "Monthly on day N"; N starts at the task's day of the month; from 29 on, the note "On the last day in shorter months."                                              |
| Ends          | `Popover` + `Calendar`, `Button` | "Never" or the end date (not before the start); an X button clears it                                                                                               |
| Apply         | `Button`                         | Writes the rule; on the series' first occurrence a note says "Applies to the whole series." ("Stops the whole series." for Never); on a later one it asks the scope |

The rule starts on the task's date (for an occurrence, its own date: the series is split there). If that date did not
match the rule the task would vanish from its own day, so the picker opens with that weekday (weekly) and day of the
month (monthly) chosen, and the weekday cannot be deselected. A monthly day other than the date's moves the task to
the first matching date: the picker says "Starts on Sun, 1 Nov 2026." and the dialog follows the task there (a done task
stays on its day, and so does the dialog: the note is "The next one is on Sun, 1 Nov 2026."). A rule
that would end before its first date cannot be applied. A rule that counts from completion, old or new, starts where the
task is shown, also for an occurrence that was moved.

The note under "Counting from" (`nextRepeat` in `lib/planner/repeat.ts`) is always the real next date:

| Case                      | Completion                                                                     | Scheduled date                                                        |
| ------------------------- | ------------------------------------------------------------------------------ | --------------------------------------------------------------------- |
| Task for today or overdue | "If you complete it today, the next one is on Mon, 18 Jan 2027."               | "The next one is on Sat, 9 Jan 2027, whenever you complete this one." |
| Task in the future        | "If you complete it on Sun, 10 Jan 2027, the next one is on Sun, 31 Jan 2027." | The same                                                              |
| The rule ends before it   | "If you complete it today, there is no next one: it ends on Tue, 5 Jan 2027."  | "There is no next one: it ends on Tue, 5 Jan 2027."                   |
| A done task               | "The next one is on Mon, 18 Jan 2027."                                         | The same                                                              |

A new rule or "Never" on an occurrence after the series' first one asks the scope ("Change repeat" / "Stop
repeating"). "Only this task" takes it out of the series: with a rule it starts a new series of its own from its date
(the old series keeps its rule and skips that date), with "Never" it becomes a one-off task. "This and all future" ends
the series the day before and starts the new rule (or a one-off task) there. On the series' first occurrence nothing is
asked: the change is the whole series'.

**Scope prompt** (`scope-prompt.tsx`, `ScopePromptProvider` mounted once by the planner page, `useScopePrompt()` /
`useScopeFor()`). An `AlertDialog` titled after the action ("Edit recurring task", "Delete recurring task", "Change
repeat", "Stop repeating"; in the dialog the edit prompt adds that the answer applies until the task is closed) with Cancel, "This and all future" (outline) and "Only this task" (default, destructive for delete). It is
asked only for an occurrence, or an exception whose series still exists.

| Change                                                  | Asks?                                                                                    |
| ------------------------------------------------------- | ---------------------------------------------------------------------------------------- |
| Title, notes, color, time, subtasks (in the dialog)     | Once per dialog session, on the first change; the answer applies until the dialog closes |
| Delete                                                  | Every time                                                                               |
| A new or changed rule, "Never" in the repeat picker     | Every time, except on the series' first occurrence (the whole series changes)            |
| Done, moves (date picker, More menu, context menu, DnD) | Never: only this task                                                                    |
| Duplicate                                               | Never: the copy is a one-off task                                                        |
| Color from the context menu                             | Every time                                                                               |

The prompt opens on the first keystroke and takes focus; answering returns focus to the field with the typed text kept.
Cancelling puts the field back to the stored value and writes nothing.

**The dialog follows the task.** A change can give the task a new id (an occurrence's first change creates its
exception; "This and all future" starts a new series). The dialog keeps one session per opened task
(`task-dialog/task-editor.tsx`): its writes run one after another on the id the previous write returned, and it shows
the last loaded item while the next id loads, so it never closes or flashes in between.

### Touch gestures on a task row

A press on a task row means three things on a touch screen, told apart by time and movement. The values live in
`planner-dnd.tsx`:

| Gesture                                                               | Result                                                                 |
| --------------------------------------------------------------------- | ---------------------------------------------------------------------- |
| Tap                                                                   | Opens the task dialog                                                  |
| Moving more than 8 px (`TOUCH_DRAG_TOLERANCE_PX`) in the first 250 ms | Scrolls the page; nothing is picked up                                 |
| Holding 250 ms (`TOUCH_DRAG_DELAY_MS`)                                | Picks the task up where it is; moving it then drags, however long held |

After 250 ms the dnd-kit touch sensor activates: the task lifts at once (dragged pill, dimmed row, edge zones), so the
finger knows it can move, and the page no longer scrolls under it. Until the finger has moved more than 8 px
(`TOUCH_HOLD_TOLERANCE_PX`) the task is "held": no insertion line, no auto-scroll, and releasing it moves nothing.
A long press never opens the context menu: the row prevents a touch `pointerdown` (which skips Radix's own 700 ms long
press) and ignores `contextmenu` while a finger is on it (Android sends one on a long press). The menu is on the row's
⋮ button instead.

## Settings layout

`layouts/settings/layout.tsx` wraps every `settings/*` page (and the password confirmation card, which floats over it):
a plain full-screen page on `bg-background`, with no app sidebar, header bar or breadcrumbs. The planner is the only
way in and out.

| Part        | Desktop (≥1024px, `lg:`)                                                                                                                                  | Phone and tablet                                                                                   |
| ----------- | --------------------------------------------------------------------------------------------------------------------------------------------------------- | -------------------------------------------------------------------------------------------------- |
| Frame       | Centered column, at most 1024px (`max-w-5xl`), 32px side padding; the page scrolls as a whole                                                             | 16px side padding                                                                                  |
| Top         | "Back to planner": ghost `sm` `Button` with `ArrowLeft` (`rtl:rotate-180`), links to `/`                                                                  | Same                                                                                               |
| Heading     | `Heading` "Settings" with "Manage your profile and account settings"                                                                                      | Same                                                                                               |
| Section nav | A 192px column of ghost `sm` buttons, the current one `bg-muted` and `aria-current="page"`                                                                | One row of the same buttons that scrolls sideways, scrolled to the current one, then a `Separator` |
| Content     | The page, at most 576px wide (`max-w-xl`), sections 48px apart                                                                                            | Full width                                                                                         |
| Footer      | After a `Separator`: "Back to planner" (outline) at the start; Send feedback, Repository, Documentation and Log out (muted ghost `sm` buttons) at the end | Wraps onto two lines                                                                               |

Hooks for browser checks: `[data-test="settings-back"]` (top), `[data-test="settings-back-bottom"]` (footer),
`[data-test="send-feedback"]` and `[data-test="logout-button"]`.

## Settings › Data

Export and import are for registered users only, on their own settings page (`/settings/data`, `pages/settings/data.tsx`,
listed last in the settings nav); guests and the planner's account menu have no entry for them. The page has three
small `Heading` sections: "Export data" (a filled button), "Import data" (an outline button) and "File format" (a short
description).

"Export data" downloads `plain-week-export-YYYY-MM-DD.json` and confirms with a toast ("Exported 12 tasks", with a
"may be missing changes from other devices" description when the page could not sync first); the button shows a
`Spinner` while the file is built, and an empty planner gets "There are no tasks to export." instead of a file. The
Import button shows a `Spinner` while the chosen file is read. "Import data…" opens the file picker (`.json`), then an `AlertDialog`
previews the file ("12 tasks (2 recurring) will be added. Your existing tasks will stay unchanged.") with Cancel /
Import. While importing, a `Progress` bar fills and the dialog cannot be dismissed; it closes with a toast ("Imported 12
tasks"). The rows are planned when Import is pressed, so positions follow any task added while the preview was open; a
second click does nothing. An invalid file never opens the dialog: a `toast.error` says why ("This is not a Plain Week
export file."). The hook and dialog live in `components/data-transfer.tsx` (`useDataTransfer`); behaviour is in
[architecture.md](./architecture.md#export-format).

## Settings › Preferences

Planner behaviour, per device, at `/settings/preferences` (`pages/settings/preferences.tsx`, between Appearance and
Data in the settings nav; registered users only, like every settings page). One small `Heading` section, "Planner",
holds a row per preference: a `Label` with a short `text-muted-foreground` explanation on the start side and a
`Switch` on the end side (`flex items-start justify-between gap-4`, so it mirrors in RTL). The only preference so far is
"Move unfinished tasks to today", on by default; it applies at once, with no save button. When it moves tasks the
planner shows one plain toast ("Moved 3 unfinished tasks to today"). Behaviour is in
[architecture.md](./architecture.md#carry-over-unfinished-tasks).

A second section, "Language", shows only when the instance offers more than English (translation files, see
[self-hosting.md](./self-hosting.md#translations)): one row with the `Label`, a hint and a shadcn `Select`
(`components/language-select.tsx`) listing "Browser default" and each language by its own name ("Deutsch", via
`Intl.DisplayNames`). Unlike the planner preferences it belongs to the account (`PATCH /settings/language`); once saved,
the page reloads in the new language.

## Settings › Labels

Names for the task colors at `/settings/labels` (`pages/settings/labels.tsx`, right after Preferences in the settings
nav). One small `Heading` ("Labels", saying that `#name` in a new task applies one and that names sync), then a bordered
list (`divide-y rounded-lg border`), one row per label in `TASK_COLORS` order without `none`: the swatch and the color
name as the `Label` of an `Input` (placeholder the color name, `maxLength` 24), the tag it gives (`#deep-work`, mono,
muted) and, while the name is custom, a ghost icon button (`RotateCcw`, "Reset Pink to its color name", tooltip "Use
the color name"). On phones the swatch and name sit above the field. There is no save button: a valid name is saved
locally once typing pauses (400 ms), on blur or Enter. An invalid one (`validateLabelNames`, checked against the names
the other colors have) stays in the field with `aria-invalid` and an `InputError` under it ("Already used by Pink. Pick
another name.", "“Green” is the name of another color.") and is not saved; the tag keeps showing the stored name.
Typing the color's own name counts as no custom name. A muted footnote says an empty name uses the color name and that
renaming never recolors tasks. The page mounts `SyncProvider`, so renames push while it is open; each field's draft,
validation and debounced save live in `hooks/use-label-name-field.ts`.

## Settings › Notifications

Web Push reminders at `/settings/notifications` (`pages/settings/notifications.tsx`, between Labels and
Integrations in the settings nav, shown only when the shared prop `notifications.enabled` is true). One small `Heading`
("Notifications"), a short paragraph saying exactly what is sent (one notification each morning with the pending
tasks without a time, and one 5 minutes before a timed task; opening one opens its task, or the planner when it lists
several), then:

- **This device**: the Preferences row pattern (`Label` and explanation on the start side, `Switch` on the end side)
  for "Notifications on this device". Turning it on asks for the browser permission; a `Spinner` sits next to the
  switch while it works and a toast confirms ("Notifications are on for this device."); a dismissed permission prompt
  gets a `toast.info`, a failure a `toast.error` (offline, or "reload and try again"). The hint under the label says
  signing out turns them off on this device. When the device can't have notifications the switch is disabled and an
  `Alert` (with a lucide icon) explains why: blocked by the browser (how to allow them again), not available in this browser, or, on
  iPhone/iPad in Safari, "Add Plain Week to your Home Screen" (iOS 16.4+).
- **Morning notifications**: the account's time, a native `Input type="time"` (`w-32 tabular-nums`, like the task
  time picker) in an Inertia `Form` with a Save button (the server's flash toast confirms), and the time zone in use
  below it.

## Settings › Integrations

Optional connections to other services at `/settings/integrations` (`pages/settings/integrations.tsx`, between
Preferences and Data in the settings nav). The nav entry and the page are always there, because the calendar feed
needs nothing configured; the Google Calendar card shows only when the instance has its keys (shared prop
`integrations`). Settings nav entries are a list in `layouts/settings/layout.tsx`; an entry with a `visible(props)`
predicate is shown only when it returns true.

One small `Heading` ("Integrations"), then a `Card` per integration: Google Calendar (when offered), then the calendar
feed. Google Calendar has three states:

- **Not connected**: a short description and a filled "Connect" button (a plain link: the browser leaves for Google's
  consent screen and comes back to this page with a toast).
- **Connected**: "Connected to me@gmail.com…", then in the card content "Last synced 5 minutes ago." (a `<time>` with the
  full date as its title; "Waiting for the first sync." before the first run) and, when the last run had a problem, a destructive
  `Alert` with Google's message. An outline "Disconnect" button. It opens an `AlertDialog`
  ("Disconnect Google Calendar?", Cancel / a destructive Disconnect that shows a `Spinner` while it works); a toast
  confirms, or a `toast.error` asks to retry when Google could not delete the calendar.
- **Broken** (Google refused the tokens): a destructive `Badge` "Needs reconnecting" next to the title, a description
  saying why, a filled "Reconnect" button and the outline "Disconnect" (its dialog says the calendar stays in Google).

Errors from the OAuth round trip (expired sign-in, missing permission, Google down) come back as `toast.error`; a
cancelled consent screen comes back silently.

The **Calendar feed** card (`components/integrations/ics-feed-card.tsx`, the [ICS feed](./architecture.md#ics-feed))
has two states:

- **Off**: a description (Apple Calendar, iCloud, Outlook or any calendar app; read-only; refreshes every 15 minutes to
  a few hours) and a filled "Enable" button. In SaaS mode without a plan the button is disabled and a line links to
  `/plans`.
- **On**: the URL in a read-only `InputGroup` (`font-mono text-xs`, `dir="ltr"`, selects itself on focus) with a "Copy"
  `InputGroupButton` (the icon turns into a check and a toast confirms), an `Alert` "Keep this link private…", a
  `Collapsible` "How to subscribe" with one line per app, and in the footer a filled "Open in Calendar app" link (the
  same URL with `webcal://`), an outline "Regenerate URL" and a ghost "Disable", each behind an `AlertDialog` with a
  destructive action (the dialog stays open, with a `toast.error`, when the request fails). Without a plan in SaaS
  mode a destructive `Alert` says calendars stopped updating (link to `/plans`); "Open in Calendar app", "Regenerate
  URL" and the how-to are hidden, and "Disable" (outline then) always works.

## Settings › Agents & apps

Connecting AI agents to the MCP server and apps to the app API at `/settings/agents` (`pages/settings/agents.tsx`,
components in `components/agents/`, "Agents & apps" between Integrations and Data in the settings nav). Always there;
while the MCP server is off (`MCP_ENABLED=false`, `mcpUrl` null) the MCP URL, the agent tabs and an empty activity log
are hidden. One small `Heading` ("Agents & apps", "Let AI agents like Claude and apps read and plan your week"), then:

- **AI agents need a paid plan** (SaaS mode, account without a plan, MCP server on): an `Alert` with a lucide icon
  saying apps work on the free plan (with its weekly limit, `account.free.weeklyLimit`) and a link to `/plans`.
  Everything below still works; agents get the paywall error until there is a plan, while apps sync as a
  [free account](./saas.md#free-accounts). Without the MCP server there is nothing paid on the page, so no alert.
- **MCP server URL**: a `Card` with the URL in a `CopyField`.
- **Connect an agent or app**: a `Card` with `Tabs` (the list scrolls sideways on narrow screens). "Claude" lists the custom
  connector steps for claude.ai and Claude Desktop (OAuth, no token); "Claude Code" is the
  `claude mcp add --transport http plain-week <url> --header "Authorization: Bearer …"` command; "Other clients" a
  JSON `mcpServers` entry; "Apps" the app API: its base URL, the `Authorization: Bearer …` header, a `curl …/me` to try
  it and the OAuth server metadata URL, with a line on OAuth (PKCE, loopback or `plainweek://` redirects). The snippets
  carry `<your token>` until a token was just created, then that token. Without the MCP server the card is "Connect an
  app" with only the Apps content, no tabs.
- **Personal tokens**: a `Card` with the "New token" `Form` (`Label`, `Input` for the name, "Create" `Button` with a
  `Spinner`), then the list. A token just created is shown once in an `Alert` ("Copy the token for “Laptop” now",
  "You won't be able to see it again.") with a `CopyField`; it is a flash prop, so reloading or leaving the page drops it.
- **Connected apps**: a `Card` listing the apps the user approved on the [consent card](#oauth-consent-card).
- The token and app rows (`AgentAccessList`): name, then "Created/Connected 3 days ago · Last used 5 minutes ago"
  (`<time>` with the full date as its title; "Never used" before the first call), and an outline `sm` "Revoke" /
  "Disconnect" `Button` at the end. It opens an `AlertDialog` (Cancel / destructive confirm with a `Spinner`) because
  the agent or app loses access at once; the server's flash toast confirms. Empty lists say "No personal tokens yet." / "No
  apps connected yet.".
- **Activity** (`components/agents/activity-log.tsx`): a `Card` last, after the connections, "What agents changed in
  your planner over the last 90 days. To undo a change, ask the agent or edit the task in the planner." Each entry is
  the summary (`text-sm`, wrapping), then a muted `text-xs` line: the client name (`font-medium text-foreground`), "·",
  "Personal token" or "Connected app", "·", the relative time (`<time>` with the full date as its title). Rows are split by `divide-y`. Empty: "No
  changes by agents yet.". With more than one page, a `nav` ("Activity pages") holds outline `sm` "Newer" / "Older"
  `Button`s with chevrons (`rtl:rotate-180`) at either end; each is an Inertia `Link` (`asChild`) that reloads only the
  `activity` prop and keeps the scroll, disabled at the first or last page. Read-only: nothing to undo or revert.

`CopyField` is a `pre` (`font-mono text-xs`, `bg-muted/50`, `dir="ltr"`, wrapping for multi-line snippets) with a
`CopyButton` at its end: a ghost `icon-sm` `Button` with a `Tooltip`, whose copy icon turns into a check once copied
(`useClipboard`); a failed copy is a `toast.error`.

## Planner accent

Today's day header and the title of a week other than the current one use `--planner-accent` (text and the 2px
border) and `--planner-accent-muted` (today's weekday), exposed as `text-planner-accent`, `border-planner-accent` and
`text-planner-accent-muted`. They follow the preset's blue but are tuned per theme for contrast (WCAG AA for normal
text, 4.5:1), because the dark-mode `--primary` is only 2.2:1 on the dark background.

Today's whole day (header and rows) also sits on a translucent tint, `bg-planner-accent/6` in light and
`dark:bg-planner-accent/10` in dark (the dark accent is lighter, so it needs more to read the same). It has rounded top
corners (`rounded-t-lg`) and bleeds 10px past the start, end and top (`-mx-2.5 -mt-2.5` with matching `px-2.5 pt-2.5`),
so the header text and row rules stay exactly where the other days have them. The contrast ratios below for
`--planner-accent-muted` are measured on that tint, since today's weekday is the only place it is used.

| Token                    | Light                                           | Dark                                        |
| ------------------------ | ----------------------------------------------- | ------------------------------------------- |
| `--planner-accent`       | `oklch(0.488 0.243 264.376)` (= primary), 6.8:1 | `oklch(0.75 0.14 264.4)`, 8.7:1             |
| `--planner-accent-muted` | `oklch(0.54 0.2 264.4)`, 4.8:1 on the tint      | `oklch(0.62 0.14 264.4)`, 4.7:1 on the tint |

## Task colors

Tasks can carry one of nine colors: `none`, `pink`, `yellow`, `black`, `grey`, `cornflower`, `mango`, `green`, `lilac`
(see [architecture.md](./architecture.md)). They are the only colors not taken from the shadcn preset: they are copied
from Tweek so tasks keep their meaning, and expressed as tokens like everything else.

Each color has a pill background `--task-<color>` and a text color `--task-<color>-foreground`, defined for light
(`:root`) and dark (`.dark`) in `resources/css/app.css` and exposed to Tailwind as `bg-task-<color>` /
`text-task-<color>-foreground`. `none` has no pill (transparent, normal text).

| Color        | Light background           | Light text | Dark background             | Dark text  | Reference (Tweek) |
| ------------ | -------------------------- | ---------- | --------------------------- | ---------- | ----------------- |
| `none`       | transparent                | foreground | transparent                 | foreground | —                 |
| `pink`       | `oklch(0.552 0.196 8.6)`   | light      | `oklch(0.6 0.2 8.6)`        | light      | `#CD2C54`         |
| `yellow`     | `oklch(0.938 0.162 104.6)` | dark       | `oklch(0.9 0.155 104.6)`    | dark       | `#FDEF5D`         |
| `black`      | stone 950                  | light      | near white (inverted)       | dark       | `#000000`         |
| `grey`       | `oklch(0.83 0.004 56.4)`   | dark       | `oklch(0.444 0.011 73.639)` | light      | `#C2C2C2`         |
| `cornflower` | `oklch(0.577 0.21 270.1)`  | light      | `oklch(0.62 0.19 270.1)`    | light      | `#5167F4`         |
| `mango`      | `oklch(0.813 0.164 74.6)`  | dark       | `oklch(0.8 0.16 74.6)`      | dark       | `#FFAF23`         |
| `green`      | `oklch(0.888 0.193 160.4)` | dark       | `oklch(0.85 0.18 160.4)`    | dark       | `#21FFA1`         |
| `lilac`      | `oklch(0.705 0.235 316.3)` | dark       | `oklch(0.72 0.21 316.3)`    | dark       | `#D95CFE`         |

"Dark" text is `oklch(0.147 0.004 49.25)` and "light" text `oklch(0.985 0.001 106.423)` (the preset's foreground and
background), so the pill text is readable on either theme.

Usage rules:

- Never reference the tokens directly in components. `TASK_COLOR_STYLES` in `resources/js/lib/planner/task-colors.ts`
  is the single source of truth: per color it gives a `label`, the `pill` classes (background and text color around
  the task text; its shape and padding live in `TaskLabel`) and the `swatch` classes (for pickers). The color ids
  themselves live in `lib/db/types.ts` (`TASK_COLORS`).
- Every color but `none` is also a label the user can rename (Settings › Labels). Pickers name a color with
  `useTaskColorName()` (the effective label name), not `TASK_COLOR_STYLES[color].label`: in the item's `aria-label`,
  and in a tooltip on the swatch (`TaskColorSwatch`'s `label` prop; the tooltip sits on the swatch, not on the menu or
  toggle item, so it does not override the item's `data-state`).
- To change a color, change its two tokens in both themes and this table.
