import { AppleLogo } from '@/components/auth/social-login-buttons';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { APP_STORE_URL } from '@/lib/project';
import { cn } from '@/lib/utils';

/** Rectangular like the stores' own badges, not pills. */
const storeButton = 'h-14 justify-start gap-2.5 rounded-xl px-4';

function GooglePlayLogo() {
    return (
        <svg viewBox="0 0 24 24" aria-hidden className="size-6 shrink-0">
            <path
                fill="currentColor"
                d="M3.6 2.3c-.2.2-.3.6-.3 1v17.4c0 .4.1.8.3 1l.1.1 9.7-9.7v-.2L3.7 2.2l-.1.1Zm12.9 13-3.2-3.2v-.2l3.2-3.2.1.1 3.8 2.2c1.1.6 1.1 1.6 0 2.2l-3.8 2.2-.1-.1Zm-.1.1L13.1 12l-9.5 9.7c.4.4 1 .4 1.6.1l11.2-6.4Zm0-6.8L5.2 2.2c-.6-.4-1.2-.3-1.6.1l9.5 9.7 3.3-3.4Z"
            />
        </svg>
    );
}

/** A store button's two lines: a small one above the store's name. */
function StoreLabel({ line, store }: { line: string; store: string }) {
    return (
        <span className="flex flex-col items-start leading-tight">
            <span className="text-[0.6875rem] font-medium">{line}</span>
            <span className="text-base font-semibold">{store}</span>
        </span>
    );
}

/**
 * The native apps: the App Store link (new tab), and Google Play shown as
 * coming soon while the Android app is in review. Side by side from `sm`.
 * `testPrefix` names their `data-test` hooks (`<prefix>-app-store`,
 * `<prefix>-google-play`).
 */
export function StoreButtons({
    testPrefix,
}: {
    testPrefix: 'landing' | 'install-app';
}) {
    return (
        <div className="grid gap-3 sm:grid-cols-2">
            <Button
                asChild
                className={cn(
                    storeButton,
                    'bg-foreground text-background hover:bg-foreground/90',
                )}
            >
                <a
                    href={APP_STORE_URL}
                    target="_blank"
                    rel="noreferrer"
                    data-test={`${testPrefix}-app-store`}
                >
                    <AppleLogo className="-mt-0.5 size-6 shrink-0" />
                    <StoreLabel
                        line={t('common.appStoreLine')}
                        store="App Store"
                    />
                </a>
            </Button>
            <Button
                type="button"
                variant="outline"
                disabled
                className={cn(storeButton, 'disabled:opacity-70')}
                data-test={`${testPrefix}-google-play`}
            >
                <GooglePlayLogo />
                <StoreLabel
                    line={t('common.googlePlayLine')}
                    store="Google Play"
                />
            </Button>
        </div>
    );
}
