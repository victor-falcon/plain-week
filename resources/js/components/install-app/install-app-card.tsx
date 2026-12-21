import { usePage } from '@inertiajs/react';
import { EllipsisVertical, Share, SquarePlus } from 'lucide-react';
import { useMemo, useRef, useSyncExternalStore } from 'react';
import type { ReactNode } from 'react';
import { encode } from 'uqr';
import { FloatingCard } from '@/components/floating-card';
import { StoreButtons } from '@/components/store-buttons';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { tRich } from '@/lib/i18n/rich';
import { installAppStore } from '@/lib/install-app';

/** The planner's address as a QR code, drawn as one SVG path (black on white in both themes). */
function QrCode({ value }: { value: string }) {
    const { size, path } = useMemo(() => {
        const qr = encode(value, { ecc: 'M', border: 4 });
        let d = '';

        qr.data.forEach((row, y) =>
            row.forEach((dark, x) => {
                if (dark) {
                    d += `M${x} ${y}h1v1h-1z`;
                }
            }),
        );

        return { size: qr.size, path: d };
    }, [value]);

    return (
        <svg
            viewBox={`0 0 ${size} ${size}`}
            role="img"
            aria-label={t('pwa.qrLabel', { value })}
            shapeRendering="crispEdges"
            className="size-24 shrink-0 rounded-xl bg-white ring-1 ring-border"
            data-test="install-app-qr"
        >
            <path d={path} fill="#000" />
        </svg>
    );
}

function Steps({ title, steps }: { title: string; steps: ReactNode[] }) {
    return (
        <section className="flex flex-col gap-1.5">
            <h4 className="text-sm font-semibold">{title}</h4>
            <ol className="flex flex-col gap-1 text-[0.8125rem] leading-normal text-muted-foreground">
                {steps.map((step, index) => (
                    <li key={index} className="flex gap-2.5">
                        <span
                            aria-hidden
                            className="flex size-5 shrink-0 items-center justify-center rounded-full bg-foreground text-xs font-semibold text-background"
                        >
                            {index + 1}
                        </span>
                        <span>{step}</span>
                    </li>
                ))}
            </ol>
        </section>
    );
}

/** A highlighted menu item name inside a step. */
const strong = (text: ReactNode) => (
    <span className="font-medium text-foreground">{text}</span>
);

/** An inline icon matching the one the browser shows. */
function StepIcon({ children }: { children: ReactNode }) {
    return (
        <span className="inline-flex translate-y-0.5 text-foreground [&_svg]:size-4">
            {children}
        </span>
    );
}

/** The planner's host, emphasized inside a sentence. */
const hostText = (text: ReactNode) => (
    <span className="font-semibold break-all text-foreground">{text}</span>
);

/**
 * How to get Plain Week on a phone: the native apps first (store buttons, and
 * on a self-hosted instance how to point them at this server), then the PWA as
 * the alternative: a QR code with this instance's address and the steps for
 * iPhone (Safari) and Android (Chrome).
 * Opened from "Install mobile app" in the account menu, and once by itself on a
 * desktop's first visit (`installAppStore`).
 */
export function InstallAppCard() {
    const { auth, saas } = usePage().props;
    const signedIn = Boolean(auth?.user);
    const doneButton = useRef<HTMLButtonElement>(null);
    const url = `${window.location.origin}/`;
    const host = window.location.host;

    return (
        <FloatingCard
            title={t('pwa.installTitle')}
            description={
                signedIn
                    ? t('pwa.installDescriptionSignedIn')
                    : t('pwa.installDescriptionGuest')
            }
            onClose={installAppStore.close}
            onOpenAutoFocus={(event) => {
                event.preventDefault();
                doneButton.current?.focus();
            }}
        >
            <div className="flex flex-col gap-3">
                <StoreButtons testPrefix="install-app" />
                {!saas.enabled && (
                    <p
                        className="text-sm leading-normal text-muted-foreground"
                        data-test="install-app-self-hosted"
                    >
                        {tRich(
                            'pwa.selfHostedServer',
                            { host: hostText },
                            { host },
                        )}
                    </p>
                )}
            </div>

            <section className="flex flex-col gap-3">
                <div className="flex items-center gap-4">
                    <QrCode value={url} />
                    <div className="flex flex-col gap-1">
                        <h3 className="font-semibold">
                            {t('pwa.fromBrowser')}
                        </h3>
                        <p className="text-sm leading-normal text-muted-foreground">
                            {tRich(
                                'pwa.scanCode',
                                { host: hostText },
                                { host },
                            )}
                        </p>
                    </div>
                </div>

                <div className="grid gap-3 sm:grid-cols-2">
                    <Steps
                        title={t('pwa.iphone')}
                        steps={[
                            t('pwa.iphoneOpenSafari'),
                            tRich('pwa.iphoneShare', {
                                shareIcon: () => (
                                    <StepIcon>
                                        <Share aria-hidden />
                                    </StepIcon>
                                ),
                            }),
                            tRich('pwa.iphoneAddToHome', {
                                action: strong,
                                addIcon: () => (
                                    <StepIcon>
                                        <SquarePlus aria-hidden />
                                    </StepIcon>
                                ),
                            }),
                        ]}
                    />
                    <Steps
                        title={t('pwa.android')}
                        steps={[
                            t('pwa.androidOpenChrome'),
                            tRich('pwa.androidMenu', {
                                menuIcon: () => (
                                    <StepIcon>
                                        <EllipsisVertical aria-hidden />
                                    </StepIcon>
                                ),
                            }),
                            tRich('pwa.androidInstall', { action: strong }),
                        ]}
                    />
                </div>
            </section>

            <Button
                ref={doneButton}
                onClick={installAppStore.close}
                className="h-12 rounded-full bg-foreground text-base font-semibold text-background hover:bg-foreground/90"
                data-test="install-app-done"
            >
                {t('pwa.gotIt')}
            </Button>
        </FloatingCard>
    );
}

/** Renders the card while `installAppStore` has it open. */
export function InstallAppDialog() {
    const isOpen = useSyncExternalStore(
        installAppStore.subscribe,
        installAppStore.isOpen,
        () => false,
    );

    return isOpen ? <InstallAppCard /> : null;
}
