import { Form, usePage } from '@inertiajs/react';
import { useRef } from 'react';
import ProfileController from '@/actions/App/Http/Controllers/Settings/ProfileController';
import OidcButton from '@/components/auth/oidc-button';
import SocialLoginButtons, {
    useSocialProviders,
} from '@/components/auth/social-login-buttons';
import Heading from '@/components/heading';
import InputError from '@/components/input-error';
import PasswordInput from '@/components/password-input';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogTitle,
    DialogTrigger,
} from '@/components/ui/dialog';
import { Label } from '@/components/ui/label';
import { t } from '@/lib/i18n';
import { tRich } from '@/lib/i18n/rich';

/** Where an App Store subscriber turns auto-renew off: Apple has no server API to cancel it. */
const APP_STORE_SUBSCRIPTIONS_URL =
    'https://apps.apple.com/account/subscriptions';

/** Store subscriptions of the account that still renew: deleting cancels Google Play's but not the App Store's. */
export type StoreSubscriptions = { googlePlay: boolean; appStore: boolean };

type Props = {
    /** Confirmed recently (password, passkey or single sign-on): a password-less account needs it to delete itself. */
    passwordConfirmed?: boolean;
    /** The Google or Apple accounts linked to this account, where it can confirm instead. */
    socialConfirmProviders?: string[];
    storeSubscriptions?: StoreSubscriptions;
};

export default function DeleteUser({
    passwordConfirmed = false,
    socialConfirmProviders = [],
    storeSubscriptions = { googlePlay: false, appStore: false },
}: Props) {
    const passwordInput = useRef<HTMLInputElement>(null);
    const { auth, oidc } = usePage().props;
    // An account created through single sign-on, Google or Apple has no password to type: it confirms there first.
    const hasPassword = auth.hasPassword ?? true;
    const canConfirmWithSocial =
        useSocialProviders(socialConfirmProviders).length > 0;
    const mustConfirmFirst =
        !hasPassword &&
        !passwordConfirmed &&
        ((oidc?.enabled ?? false) || canConfirmWithSocial);

    return (
        <div className="space-y-6">
            <Heading
                variant="small"
                title={t('settings.deleteUser.title')}
                description={t('settings.deleteUser.description')}
            />
            <div className="space-y-4 rounded-lg border border-red-100 bg-red-50 p-4 dark:border-red-200/10 dark:bg-red-700/10">
                <div className="relative space-y-0.5 text-red-600 dark:text-red-100">
                    <p className="font-medium">
                        {t('settings.deleteUser.warning')}
                    </p>
                    <p className="text-sm">
                        {t('settings.deleteUser.warningText')}
                    </p>
                </div>

                <Dialog>
                    <DialogTrigger asChild>
                        <Button
                            variant="destructive"
                            data-test="delete-user-button"
                        >
                            {t('settings.deleteUser.button')}
                        </Button>
                    </DialogTrigger>
                    <DialogContent>
                        <DialogTitle>
                            {t('settings.deleteUser.dialogTitle')}
                        </DialogTitle>
                        <DialogDescription>
                            {hasPassword
                                ? t('settings.deleteUser.dialogDescription')
                                : t(
                                      'settings.deleteUser.dialogDescriptionNoPassword',
                                  )}
                        </DialogDescription>

                        {storeSubscriptions.appStore && (
                            <Alert data-test="delete-user-app-store">
                                <AlertDescription>
                                    {tRich('settings.deleteUser.appStore', {
                                        link: (text) => (
                                            <a
                                                href={
                                                    APP_STORE_SUBSCRIPTIONS_URL
                                                }
                                                target="_blank"
                                                rel="noopener noreferrer"
                                            >
                                                {text}
                                            </a>
                                        ),
                                    })}
                                </AlertDescription>
                            </Alert>
                        )}

                        {storeSubscriptions.googlePlay && (
                            <Alert data-test="delete-user-google-play">
                                <AlertDescription>
                                    {t('settings.deleteUser.googlePlay')}
                                </AlertDescription>
                            </Alert>
                        )}

                        {mustConfirmFirst ? (
                            <div className="space-y-4">
                                <p className="text-sm text-muted-foreground">
                                    {t('settings.deleteUser.confirmFirst')}
                                </p>
                                <OidcButton confirm />
                                <SocialLoginButtons
                                    confirm
                                    only={socialConfirmProviders}
                                />
                            </div>
                        ) : (
                            <Form
                                {...ProfileController.destroy.form()}
                                options={{
                                    preserveScroll: true,
                                }}
                                onError={() => passwordInput.current?.focus()}
                                resetOnSuccess
                                className="space-y-6"
                            >
                                {({
                                    resetAndClearErrors,
                                    processing,
                                    errors,
                                }) => (
                                    <>
                                        {hasPassword ? (
                                            <div className="grid gap-2">
                                                <Label
                                                    htmlFor="password"
                                                    className="sr-only"
                                                >
                                                    {t(
                                                        'settings.deleteUser.password',
                                                    )}
                                                </Label>

                                                <PasswordInput
                                                    id="password"
                                                    name="password"
                                                    ref={passwordInput}
                                                    placeholder={t(
                                                        'settings.deleteUser.password',
                                                    )}
                                                    autoComplete="current-password"
                                                />

                                                <InputError
                                                    message={errors.password}
                                                />
                                            </div>
                                        ) : (
                                            <InputError
                                                message={errors.password}
                                            />
                                        )}

                                        <DialogFooter className="gap-2">
                                            <DialogClose asChild>
                                                <Button
                                                    variant="secondary"
                                                    onClick={() =>
                                                        resetAndClearErrors()
                                                    }
                                                >
                                                    {t('common.cancel')}
                                                </Button>
                                            </DialogClose>

                                            <Button
                                                variant="destructive"
                                                disabled={processing}
                                                asChild
                                            >
                                                <button
                                                    type="submit"
                                                    data-test="confirm-delete-user-button"
                                                >
                                                    {t(
                                                        'settings.deleteUser.button',
                                                    )}
                                                </button>
                                            </Button>
                                        </DialogFooter>
                                    </>
                                )}
                            </Form>
                        )}
                    </DialogContent>
                </Dialog>
            </div>
        </div>
    );
}
