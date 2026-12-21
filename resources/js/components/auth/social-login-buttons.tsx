import { usePage } from '@inertiajs/react';
import { Button } from '@/components/ui/button';
import type { TextKey } from '@/lib/i18n';
import { t } from '@/lib/i18n';
import { cn } from '@/lib/utils';
import { redirect } from '@/routes/social';
import type { SocialError, SocialProvider } from '@/types/auth';

const PROVIDERS: SocialProvider[] = ['google', 'apple'];

const PROVIDER_NAMES: Record<SocialProvider, string> = {
    google: 'Google',
    apple: 'Apple',
};

type Props = {
    /** Re-authenticate the signed-in account there instead of typing its password. */
    confirm?: boolean;
    /** Only these providers (the ones linked to the account, when confirming). */
    only?: string[];
    className?: string;
};

/** The providers whose button shows: on for the instance, and in `only` when given. */
export function useSocialProviders(only?: string[]): SocialProvider[] {
    const { socialLogin } = usePage().props;

    return PROVIDERS.filter(
        (provider) =>
            (socialLogin?.[provider] ?? false) &&
            (only === undefined || only.includes(provider)),
    );
}

/**
 * "Continue with Google" and "Continue with Apple": full page visits to
 * `/auth/{provider}/redirect` (the provider is another site), styled after
 * Google's and Apple's button guidelines (the "G" logo on white or dark grey;
 * the Apple logo on black, white in dark mode). Renders nothing while both are
 * off.
 */
export default function SocialLoginButtons({
    confirm = false,
    only,
    className,
}: Props) {
    const providers = useSocialProviders(only);

    if (providers.length === 0) {
        return null;
    }

    return (
        <div className={cn('flex flex-col gap-3', className)}>
            {providers.map((provider) => (
                <Button
                    key={provider}
                    asChild
                    className={cn(
                        'h-11 w-full gap-2.5 rounded-full text-base font-medium shadow-none',
                        provider === 'google'
                            ? 'border border-[#747775] bg-white text-[#1f1f1f] hover:bg-[#f2f2f2] dark:border-[#8e918f] dark:bg-[#131314] dark:text-[#e3e3e3] dark:hover:bg-[#202124]'
                            : 'bg-black text-white hover:bg-black/85 dark:bg-white dark:text-black dark:hover:bg-white/90',
                    )}
                >
                    <a
                        href={redirect.url(
                            provider,
                            confirm ? { query: { confirm: 1 } } : undefined,
                        )}
                        data-test={`social-login-${provider}`}
                    >
                        {provider === 'google' ? <GoogleLogo /> : <AppleLogo />}
                        {t(
                            provider === 'google'
                                ? 'auth.continueWithGoogle'
                                : 'auth.continueWithApple',
                        )}
                    </a>
                </Button>
            ))}
        </div>
    );
}

/** Google's standard multicolour "G". */
function GoogleLogo() {
    return (
        <svg viewBox="0 0 48 48" className="size-[18px] shrink-0" aria-hidden>
            <path
                fill="#EA4335"
                d="M24 9.5c3.54 0 6.71 1.22 9.21 3.6l6.85-6.85C35.9 2.38 30.47 0 24 0 14.62 0 6.51 5.38 2.56 13.22l7.98 6.19C12.43 13.72 17.74 9.5 24 9.5z"
            />
            <path
                fill="#4285F4"
                d="M46.98 24.55c0-1.57-.15-3.09-.38-4.55H24v9.02h12.94c-.58 2.96-2.26 5.48-4.78 7.18l7.73 6c4.51-4.18 7.09-10.36 7.09-17.65z"
            />
            <path
                fill="#FBBC05"
                d="M10.53 28.59c-.48-1.45-.76-2.99-.76-4.59s.27-3.14.76-4.59l-7.98-6.19C.92 16.46 0 20.12 0 24c0 3.88.92 7.54 2.56 10.78l7.97-6.19z"
            />
            <path
                fill="#34A853"
                d="M24 48c6.48 0 11.93-2.13 15.89-5.81l-7.73-6c-2.15 1.45-4.92 2.3-8.16 2.3-6.26 0-11.57-4.22-13.47-9.91l-7.98 6.19C6.51 42.62 14.62 48 24 48z"
            />
        </svg>
    );
}

/** The Apple logo, in the button's text colour. */
export function AppleLogo({
    className = '-mt-0.5 size-[18px] shrink-0',
}: {
    className?: string;
}) {
    return (
        <svg
            viewBox="0 0 814 1000"
            className={className}
            fill="currentColor"
            aria-hidden
        >
            <path d="M788.1 340.9c-5.8 4.5-108.2 62.2-108.2 190.5 0 148.4 130.3 200.9 134.2 202.2-.6 3.2-20.7 71.9-68.7 141.9-42.8 61.6-87.5 123.1-155.5 123.1s-85.5-39.5-164-39.5c-76.5 0-103.7 40.8-165.9 40.8s-105.6-57-155.5-127C46.7 790.7 0 663 0 541.8c0-194.4 126.4-297.5 250.8-297.5 66.1 0 121.2 43.4 162.7 43.4 39.5 0 101.1-46 176.3-46 28.5 0 130.9 2.6 198.3 99.2zm-234-181.5c31.1-36.9 53.1-88.1 53.1-139.3 0-7.1-.6-14.3-1.9-20.1-50.6 1.9-110.8 33.7-147.1 75.8-28.5 32.4-55.1 83.6-55.1 135.5 0 7.8 1.3 15.6 1.9 18.1 3.2.6 8.4 1.3 13.6 1.3 45.4 0 102.5-30.4 135.5-71.3z" />
        </svg>
    );
}

/** The reasons a sign-in with Google or Apple may be refused, and their message. */
const SOCIAL_ERRORS: Record<string, TextKey> = {
    failed: 'auth.socialError.failed',
    cancelled: 'auth.socialError.cancelled',
    missing_email: 'auth.socialError.missing_email',
    unverified_email: 'auth.socialError.unverified_email',
    linked_elsewhere: 'auth.socialError.linked_elsewhere',
    registration_closed: 'auth.socialError.registration_closed',
    wrong_account: 'auth.socialError.wrong_account',
};

/** The message for a refused sign-in with Google or Apple (a generic one for an unknown reason). */
export function socialErrorMessage(
    error: SocialError | null | undefined,
): string | null {
    if (!error?.reason) {
        return null;
    }

    return t(SOCIAL_ERRORS[error.reason] ?? 'auth.socialError.failed', {
        provider: PROVIDER_NAMES[error.provider] ?? error.provider,
    });
}
