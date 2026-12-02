export type User = {
    id: number;
    name: string;
    email: string;
    avatar?: string;
    email_verified_at: string | null;
    two_factor_enabled?: boolean;
    /** The interface language picked in Settings › Preferences; null follows the browser. */
    language?: string | null;
    created_at: string;
    updated_at: string;
    [key: string]: unknown;
};

export type Auth = {
    user: User;
    /** False for an account created through single sign-on that never set a password. */
    hasPassword: boolean;
};

/** Single sign-on through an OpenID Connect IdP (`OIDC_*`). */
export type Oidc = {
    enabled: boolean;
    /** `OIDC_ONLY`: the IdP is the only way in (no password login, sign-up form or reset). */
    only: boolean;
    /** The button text (`OIDC_LABEL`); null shows the translated default. */
    label: string | null;
};

/** "Continue with Google" / "Continue with Apple" (config/social_login.php): which providers are on. */
export type SocialLogin = {
    google: boolean;
    apple: boolean;
};

/** An identity provider of the web sign-in, the same as the native apps'. */
export type SocialProvider = keyof SocialLogin;

/** Why a sign-in with Google or Apple was turned down (`SocialLoginController`, `NativeSignInRefused`). */
export type SocialError = {
    provider: SocialProvider;
    reason: string;
};

/** SaaS mode (`SAAS_ENABLED`): accounts without a paid plan sync as free accounts, with a weekly limit on new tasks. */
export type Saas = {
    enabled: boolean;
};

/** Integrations this instance offers; each needs its own credentials. */
export type Integrations = {
    googleCalendar: boolean;
    /** The ICS subscription feed: needs nothing configured, so always true. */
    icsFeed: boolean;
};

/** Web Push on this instance (`VAPID_*` keys); the key is base64url. */
export type Notifications = {
    enabled: boolean;
    vapidPublicKey: string | null;
};

/** The MCP server for AI agents (`MCP_ENABLED`); Settings › Agents & apps shows its MCP part only while it is on. */
export type Mcp = {
    enabled: boolean;
};

export type Plan = 'weekly' | 'monthly' | 'lifetime';

/** A free account's weekly limit on new tasks (SaaS mode, no plan). */
export type FreeTier = {
    weeklyLimit: number;
    /** New tasks created this ISO week, in the user's time zone. */
    createdThisWeek: number;
    /** When the week starts over: the next Monday 00:00 in the user's time zone, as an ISO 8601 UTC instant. */
    resetsAt: string;
};

/** The signed-in account's entitlement. `hasAccess` is always true when SaaS mode is off. */
export type Account = {
    hasAccess: boolean;
    plan: Plan | null;
    /** The weekly limit of a free account; null with a plan or on a self-hosted instance. */
    free: FreeTier | null;
};

export type Passkey = {
    id: number;
    name: string;
    authenticator: string | null;
    created_at_diff: string;
    last_used_at_diff: string | null;
};

export type TwoFactorSetupData = {
    svg: string;
    url: string;
};

export type TwoFactorSecretKey = {
    secretKey: string;
};
