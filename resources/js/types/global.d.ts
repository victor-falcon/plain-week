import type {
    Account,
    Auth,
    Integrations,
    Mcp,
    Notifications,
    Oidc,
    Saas,
    SocialLogin,
} from '@/types/auth';

import type { Celebration, FlashToast } from '@/types/ui';

import type { I18nProps } from '@/lib/i18n';

declare module 'react' {
    interface InputHTMLAttributes<T> {
        passwordrules?: string;
    }
}

declare module '@inertiajs/core' {
    export interface InertiaConfig {
        /** One-time data the server flashes with `Inertia::flash()`. */
        flashDataType: {
            toast?: FlashToast;
            celebration?: Celebration;
            [key: string]: unknown;
        };
        sharedPageProps: {
            name: string;
            auth: Auth;
            /** Sign-up is open (REGISTRATION_ENABLED, or an instance with no users yet). */
            canRegister: boolean;
            saas: Saas;
            oidc: Oidc;
            /** "Continue with Google" / "Continue with Apple": which buttons show. */
            socialLogin: SocialLogin;
            /** "Send feedback" target: a mailto: in SaaS mode, GitHub Discussions otherwise. */
            feedbackUrl: string;
            integrations: Integrations;
            notifications: Notifications;
            mcp: Mcp;
            account: Account | null;
            i18n: I18nProps;
            [key: string]: unknown;
        };
    }
}
