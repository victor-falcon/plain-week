import { Head, usePage } from '@inertiajs/react';
import { useState } from 'react';
import AppLogoIcon from '@/components/app-logo-icon';
import { AuthFootnote, AuthSubmit } from '@/components/auth/auth-form';
import { FloatingCard } from '@/components/floating-card';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { approve, deny } from '@/routes/passport/authorizations';
import { t } from '@/lib/i18n';
import { tRich } from '@/lib/i18n/rich';

type Props = {
    client: { id: string; name: string };
    /** Where Approve and Deny send the browser back to. */
    redirectHost: string | null;
    state: string | null;
    authToken: string;
    csrfToken: string;
};

/** The fields Passport's approve and deny endpoints read from the session's request. */
function HiddenFields({
    client,
    state,
    authToken,
    csrfToken,
}: Pick<Props, 'client' | 'state' | 'authToken' | 'csrfToken'>) {
    return (
        <>
            <input type="hidden" name="_token" value={csrfToken} />
            <input type="hidden" name="state" value={state ?? ''} />
            <input type="hidden" name="client_id" value={client.id} />
            <input type="hidden" name="auth_token" value={authToken} />
        </>
    );
}

/**
 * The OAuth consent card an AI agent (an MCP client such as claude.ai) or a
 * native app sends the user to before it can use their planner. Approve and Deny are plain
 * form posts: Passport answers them with a redirect back to the app.
 */
export default function Authorize({
    client,
    redirectHost,
    state,
    authToken,
    csrfToken,
}: Props) {
    const [submitting, setSubmitting] = useState<'approve' | 'deny' | null>(
        null,
    );
    const fields = { client, state, authToken, csrfToken };
    // The shared `auth.user`: the page has no `account` prop of its own, so the
    // shared one (the plan, read by SyncProvider) stays intact.
    const { auth } = usePage().props;

    return (
        <>
            <Head title={t('auth.connectAnApp')} />

            <FloatingCard
                title={t('auth.connectTitle', { client: client.name })}
                description={t('auth.connectDescription', {
                    client: client.name,
                    email: auth.user.email,
                })}
                toolbar={<AppLogoIcon className="size-9" aria-hidden />}
            >
                {redirectHost !== null && (
                    <p
                        className="rounded-2xl bg-muted px-4 py-3 text-sm text-muted-foreground"
                        data-test="oauth-redirect-host"
                    >
                        {tRich(
                            'auth.approvingSendsYouBack',
                            {
                                host: (text) => (
                                    <span className="font-semibold break-all text-foreground">
                                        {text}
                                    </span>
                                ),
                            },
                            { host: redirectHost },
                        )}
                    </p>
                )}

                <div className="flex flex-col gap-3">
                    <form
                        method="post"
                        action={approve.url()}
                        onSubmit={() => setSubmitting('approve')}
                    >
                        <HiddenFields {...fields} />
                        <AuthSubmit
                            processing={submitting === 'approve'}
                            disabled={submitting !== null}
                            data-test="oauth-approve"
                        >
                            {t('auth.approve')}
                        </AuthSubmit>
                    </form>

                    <form
                        {...deny.form()}
                        onSubmit={() => setSubmitting('deny')}
                    >
                        <HiddenFields {...fields} />
                        <Button
                            type="submit"
                            variant="ghost"
                            disabled={submitting !== null}
                            className="h-12 w-full rounded-full text-base font-semibold"
                            data-test="oauth-deny"
                        >
                            {submitting === 'deny' && <Spinner />}
                            {t('auth.deny')}
                        </Button>
                    </form>
                </div>

                <AuthFootnote>{t('auth.disconnectAnytime')}</AuthFootnote>
            </FloatingCard>
        </>
    );
}
