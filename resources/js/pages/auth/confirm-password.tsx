import { Form, Head, router } from '@inertiajs/react';
import {
    index as confirmOptions,
    store as confirmStore,
} from '@/actions/Laravel/Passkeys/Http/Controllers/PasskeyConfirmationController';
import {
    AuthField,
    AuthStatus,
    AuthSubmit,
    authInputClass,
} from '@/components/auth/auth-form';
import OidcButton, { oidcErrorMessage } from '@/components/auth/oidc-button';
import SocialLoginButtons, {
    socialErrorMessage,
    useSocialProviders,
} from '@/components/auth/social-login-buttons';
import { FloatingCard } from '@/components/floating-card';
import InputError from '@/components/input-error';
import PasskeyVerify from '@/components/passkey-verify';
import PasswordInput from '@/components/password-input';
import { store } from '@/routes/password/confirm';
import { edit as editProfile } from '@/routes/profile';
import { t } from '@/lib/i18n';
import type { SocialError } from '@/types/auth';

/** Closing goes to the settings the card floats over, not to the protected page. */
function leave(): void {
    router.visit(editProfile(), { replace: true });
}

type Props = {
    /** False for an account created through single sign-on: it confirms at the IdP (or with a passkey). */
    hasPassword: boolean;
    /** The account is linked to the instance's IdP, so logging in there again confirms it is them. */
    canConfirmWithOidc: boolean;
    /** Why the re-authentication at the IdP was turned down. */
    oidcError?: string | null;
    /** The Google or Apple accounts linked to this account, where it can sign in again instead. */
    socialConfirmProviders: string[];
    /** Why the re-authentication with Google or Apple was turned down. */
    socialError?: SocialError | null;
};

/**
 * Asked before a sensitive setting (Settings › Security: password, passkeys,
 * two-factor), as a card over the settings.
 */
export default function ConfirmPassword({
    hasPassword = true,
    canConfirmWithOidc = false,
    oidcError,
    socialConfirmProviders = [],
    socialError,
}: Partial<Props>) {
    const errorMessage =
        oidcErrorMessage(oidcError) ?? socialErrorMessage(socialError);
    const canConfirmWithSocial =
        useSocialProviders(socialConfirmProviders).length > 0;
    const canConfirmElsewhere = canConfirmWithOidc || canConfirmWithSocial;
    // Without a password nor a provider to sign in again (turned off since), the form stays: resetting the password
    // by email is the way back.
    const showPasswordForm = hasPassword || !canConfirmElsewhere;

    return (
        <>
            <Head title={t('auth.confirmPassword')} />

            <FloatingCard
                title={
                    hasPassword
                        ? t('auth.confirmYourPassword')
                        : t('auth.confirmItIsYou')
                }
                description={
                    hasPassword
                        ? t('auth.confirmPasswordDescription')
                        : canConfirmWithOidc || !canConfirmWithSocial
                          ? t('auth.confirmWithSsoDescription')
                          : t('auth.confirmWithSocialDescription')
                }
                onClose={leave}
            >
                {errorMessage && (
                    <InputError
                        message={errorMessage}
                        role="alert"
                        className="text-center"
                    />
                )}

                {!hasPassword && !canConfirmElsewhere && (
                    <AuthStatus>{t('auth.confirmNoWayDescription')}</AuthStatus>
                )}

                {canConfirmWithOidc && (
                    <OidcButton confirm primary={!hasPassword} />
                )}

                <SocialLoginButtons confirm only={socialConfirmProviders} />

                <PasskeyVerify
                    routes={{
                        options: confirmOptions(),
                        submit: confirmStore(),
                    }}
                    label={t('auth.confirmWithPasskey')}
                    loadingLabel={t('auth.confirming')}
                    separator={
                        showPasswordForm
                            ? t('auth.orConfirmWithPassword')
                            : false
                    }
                />

                {showPasswordForm && (
                    <Form
                        {...store.form()}
                        resetOnSuccess={['password']}
                        className="flex flex-col gap-5"
                    >
                        {({ processing, errors }) => (
                            <>
                                <AuthField
                                    id="password"
                                    label={t('auth.password')}
                                    error={errors.password}
                                >
                                    <PasswordInput
                                        id="password"
                                        name="password"
                                        placeholder={t(
                                            'auth.passwordPlaceholder',
                                        )}
                                        autoComplete="current-password"
                                        autoFocus
                                        aria-invalid={!!errors.password}
                                        className={authInputClass}
                                    />
                                </AuthField>

                                <AuthSubmit
                                    processing={processing}
                                    data-test="confirm-password-button"
                                >
                                    {t('auth.confirmPassword')}
                                </AuthSubmit>
                            </>
                        )}
                    </Form>
                )}
            </FloatingCard>
        </>
    );
}
