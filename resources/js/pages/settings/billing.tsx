import { Head, Link, usePage } from '@inertiajs/react';
import { useLiveQuery } from 'dexie-react-hooks';
import { ExternalLink } from 'lucide-react';
import { LegalLinks } from '@/components/billing/legal-links';
import { LifetimePrice } from '@/components/billing/lifetime-price';
import type { LifetimeOffer } from '@/components/billing/offers';
import Heading from '@/components/heading';
import { Button } from '@/components/ui/button';
import {
    Card,
    CardContent,
    CardDescription,
    CardFooter,
    CardHeader,
    CardTitle,
} from '@/components/ui/card';
import { Spinner } from '@/components/ui/spinner';
import { useCheckout } from '@/hooks/use-checkout';
import { estimateFreeTier } from '@/lib/billing/free-limit';
import { intlLocale, t } from '@/lib/i18n';
import { plans, portal } from '@/routes/billing';
import type { FreeTier, Plan } from '@/types';

type Store = 'app_store' | 'google_play';

/** The plan bought in a native app's store, managed there. */
type StorePurchase = {
    store: Store;
    plan: Plan | null;
    state: 'active' | 'canceled' | 'grace_period';
    /** Null for lifetime. */
    expiresAt: string | null;
    /** Null when the store does not say (Google Play). */
    purchasedAt: string | null;
    /** The store's page to change or cancel it; null for lifetime. */
    manageUrl: string | null;
};

/** Each store's name. */
const STORES: Record<Store, { name: () => string }> = {
    app_store: { name: () => t('settings.billing.storeAppStore') },
    google_play: { name: () => t('settings.billing.storeGooglePlay') },
};

type Props = {
    plan: Plan | null;
    lifetimeSince: string | null;
    subscription: {
        paymentFailed: boolean;
        cancelled: boolean;
        endsAt: string | null;
        renewsAt: string | null;
    } | null;
    storePurchase: StorePurchase | null;
    /** Store subscriptions that keep renewing next to the plan, longest first. */
    renewingStoreSubscriptions: StorePurchase[];
    hasStripeCustomer: boolean;
    lifetimeOffer: LifetimeOffer | null;
};

function formatDate(iso: string | null): string {
    return iso === null
        ? ''
        : new Intl.DateTimeFormat(intlLocale(), { dateStyle: 'long' }).format(
              new Date(iso),
          );
}

/**
 * A free account's week: the server's count plus the tasks made on this
 * device it has not seen yet (the same estimate as the limit sheet).
 */
function FreePlan({ free }: { free: FreeTier }) {
    const { auth } = usePage().props;
    const createdAt = auth.user?.created_at ?? null;
    // Without the account's age a guest's tasks cannot be told apart: the server's count only.
    const estimate = useLiveQuery(
        () => (createdAt ? estimateFreeTier(free, createdAt) : null),
        [free, createdAt],
    );
    const summary = estimate?.summary ?? free;
    const used = estimate?.used ?? free.createdThisWeek;

    return (
        <>
            <CardTitle>{t('settings.billing.freePlan')}</CardTitle>
            <CardDescription data-test="free-usage">
                {t('settings.billing.freeUsage', {
                    used: Math.min(used, summary.weeklyLimit),
                    limit: summary.weeklyLimit,
                    date: new Intl.DateTimeFormat(intlLocale(), {
                        weekday: 'long',
                    }).format(new Date(summary.resetsAt)),
                })}
            </CardDescription>
        </>
    );
}

/** Where a store subscription stands and where it is managed. */
function storeStatus({ store, state, expiresAt }: StorePurchase): string {
    const params = { store: STORES[store].name(), date: formatDate(expiresAt) };

    switch (state) {
        case 'grace_period':
            return t('settings.billing.storePaymentFailed', params);
        case 'canceled':
            return t('settings.billing.storeEndsOn', params);
        default:
            return t('settings.billing.storeRenewsOn', params);
    }
}

/** A plan bought in the App Store or Google Play: its date and where it is managed. */
function StorePlan({ storePurchase }: { storePurchase: StorePurchase }) {
    if (storePurchase.expiresAt === null) {
        return (
            <>
                <CardTitle>{t('settings.billing.lifetime')}</CardTitle>
                <CardDescription>
                    {storePurchase.purchasedAt
                        ? t('settings.billing.storeLifetimeOn', {
                              store: STORES[storePurchase.store].name(),
                              date: formatDate(storePurchase.purchasedAt),
                          })
                        : t('settings.billing.storeLifetime', {
                              store: STORES[storePurchase.store].name(),
                          })}
                </CardDescription>
            </>
        );
    }

    return (
        <>
            <CardTitle>
                {storePurchase.plan === 'monthly'
                    ? t('settings.billing.monthly')
                    : t('settings.billing.weekly')}
            </CardTitle>
            <CardDescription data-test="store-plan">
                {storeStatus(storePurchase)}
            </CardDescription>
        </>
    );
}

/**
 * Opens the store's page for a subscription in a new tab; the main action
 * while the store retries a failed payment of the plan.
 */
function ManageInStore({
    storePurchase,
    primary = false,
}: {
    storePurchase: StorePurchase;
    primary?: boolean;
}) {
    if (storePurchase.manageUrl === null) {
        return null;
    }

    return (
        <Button
            variant={
                primary && storePurchase.state === 'grace_period'
                    ? 'default'
                    : 'outline'
            }
            asChild
        >
            <a
                href={storePurchase.manageUrl}
                target="_blank"
                rel="noopener noreferrer"
                data-test="manage-in-store"
            >
                {t('settings.billing.storeManage', {
                    store: STORES[storePurchase.store].name(),
                })}{' '}
                <span className="sr-only">
                    {t('settings.billing.opensInNewTab')}
                </span>
                <ExternalLink aria-hidden="true" />
            </a>
        </Button>
    );
}

/**
 * A store subscription that still charges next to the plan: what it is,
 * when it renews and where to cancel it.
 */
function RenewingStoreSubscription({
    storePurchase,
}: {
    storePurchase: StorePurchase;
}) {
    const params = {
        plan:
            storePurchase.plan === 'monthly'
                ? t('settings.billing.monthly')
                : t('settings.billing.weekly'),
        store: STORES[storePurchase.store].name(),
        date: formatDate(storePurchase.expiresAt),
    };

    return (
        <div
            className="flex flex-col items-start gap-2"
            data-test="store-also-renewing"
        >
            <p className="text-sm text-muted-foreground">
                {storePurchase.state === 'grace_period'
                    ? t('settings.billing.storeAlsoRetrying', params)
                    : t('settings.billing.storeAlsoRenewing', params)}
            </p>
            <ManageInStore storePurchase={storePurchase} />
        </div>
    );
}

function CurrentPlan({
    plan,
    lifetimeSince,
    subscription,
}: Pick<Props, 'plan' | 'lifetimeSince' | 'subscription'>) {
    if (plan === 'lifetime') {
        return (
            <>
                <CardTitle>{t('settings.billing.lifetime')}</CardTitle>
                <CardDescription>
                    {lifetimeSince
                        ? t('settings.billing.lifetimeSince', {
                              date: formatDate(lifetimeSince),
                          })
                        : t('settings.billing.lifetimeDescription')}
                </CardDescription>
            </>
        );
    }

    if (subscription?.paymentFailed) {
        return (
            <>
                <CardTitle>{t('settings.billing.paymentFailed')}</CardTitle>
                <CardDescription>
                    {t('settings.billing.paymentFailedDescription')}
                </CardDescription>
            </>
        );
    }

    if (plan === 'weekly' || plan === 'monthly') {
        return (
            <>
                <CardTitle>
                    {plan === 'monthly'
                        ? t('settings.billing.monthly')
                        : t('settings.billing.weekly')}
                </CardTitle>
                <CardDescription>
                    {subscription?.cancelled
                        ? t('settings.billing.cancelled', {
                              date: formatDate(subscription.endsAt),
                          })
                        : subscription?.renewsAt
                          ? t('settings.billing.renewsOn', {
                                date: formatDate(subscription.renewsAt),
                            })
                          : plan === 'monthly'
                            ? t('settings.billing.renewsMonthly')
                            : t('settings.billing.renewsWeekly')}
                </CardDescription>
            </>
        );
    }

    return (
        <>
            <CardTitle>{t('settings.billing.noPlan')}</CardTitle>
            <CardDescription>
                {t('settings.billing.noPlanDescription')}
            </CardDescription>
        </>
    );
}

/** Settings › Billing (SaaS mode only). */
export default function Billing({
    plan,
    lifetimeSince,
    subscription,
    storePurchase,
    renewingStoreSubscriptions,
    hasStripeCustomer,
    lifetimeOffer,
}: Props) {
    const { start, pending } = useCheckout();
    const free = usePage().props.account?.free ?? null;

    return (
        <>
            <Head title={t('settings.billing.title')} />

            <h1 className="sr-only">{t('settings.billing.title')}</h1>

            <div className="space-y-6">
                <Heading
                    variant="small"
                    title={t('settings.billing.title')}
                    description={t('settings.billing.description')}
                />

                <Card data-test="current-plan">
                    <CardHeader>
                        {free !== null &&
                        plan === null &&
                        subscription === null ? (
                            <FreePlan free={free} />
                        ) : storePurchase !== null ? (
                            <StorePlan storePurchase={storePurchase} />
                        ) : (
                            <CurrentPlan
                                plan={plan}
                                lifetimeSince={lifetimeSince}
                                subscription={subscription}
                            />
                        )}
                    </CardHeader>
                    {renewingStoreSubscriptions.length > 0 && (
                        <CardContent className="space-y-4">
                            {renewingStoreSubscriptions.map((purchase) => (
                                <RenewingStoreSubscription
                                    key={`${purchase.store}-${purchase.plan}-${purchase.expiresAt}`}
                                    storePurchase={purchase}
                                />
                            ))}
                        </CardContent>
                    )}
                    <CardFooter className="flex-wrap gap-2">
                        {plan === null && subscription === null && (
                            <Button asChild>
                                <Link href={plans()}>
                                    {t('settings.billing.choosePlan')}
                                </Link>
                            </Button>
                        )}
                        {storePurchase !== null && (
                            <ManageInStore
                                storePurchase={storePurchase}
                                primary
                            />
                        )}
                        {hasStripeCustomer && (
                            <Button
                                variant={
                                    subscription?.paymentFailed
                                        ? 'default'
                                        : 'outline'
                                }
                                asChild
                            >
                                <a href={portal.url()}>
                                    {subscription === null
                                        ? t('settings.billing.invoices')
                                        : t('settings.billing.manage')}
                                </a>
                            </Button>
                        )}
                    </CardFooter>
                </Card>

                {(plan === 'weekly' || plan === 'monthly') && lifetimeOffer && (
                    <Card data-test="upgrade-lifetime">
                        <CardHeader>
                            <CardTitle>
                                {t('settings.billing.upgrade')}
                            </CardTitle>
                            <CardDescription>
                                {t('settings.billing.upgradeDescription')}
                            </CardDescription>
                        </CardHeader>
                        <CardContent>
                            <LifetimePrice offer={lifetimeOffer} />
                        </CardContent>
                        <CardFooter>
                            <Button
                                disabled={pending !== null}
                                onClick={() => start('lifetime')}
                            >
                                {pending === 'lifetime' && <Spinner />}
                                {t('settings.billing.upgrade')}
                            </Button>
                        </CardFooter>
                    </Card>
                )}

                <LegalLinks className="justify-start" />
            </div>
        </>
    );
}
