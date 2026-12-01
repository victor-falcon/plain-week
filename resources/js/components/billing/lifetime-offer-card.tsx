import { Link } from '@inertiajs/react';
import { useEffect } from 'react';
import { AuthFootnote, AuthSubmit } from '@/components/auth/auth-form';
import { LegalLinks } from '@/components/billing/legal-links';
import { FloatingCard } from '@/components/floating-card';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { useCheckout } from '@/hooks/use-checkout';
import { t } from '@/lib/i18n';
import { send } from '@/lib/sync/transport';
import { home } from '@/routes';
import { seen as markSeen } from '@/routes/billing/lifetime-offer';

type Props = {
    /** The Lifetime price, formatted ("€49.99"). */
    price: string;
};

/**
 * The one-time Lifetime offer (SaaS mode), shown in place of the plan choice
 * when a free account presses "Continue free" for the first time: one
 * payment instead of a subscription, or on to the planner free. Opening it
 * tells the server, so it never opens again by itself for this account (a
 * failed request only means it may show once more).
 */
export function LifetimeOfferCard({ price }: Props) {
    const { start, pending } = useCheckout();

    useEffect(() => {
        const route = markSeen();

        send(route.url, { method: route.method.toUpperCase() }).catch(() => {
            // Offline or the server is down: it may show once more.
        });
    }, []);

    return (
        <FloatingCard
            title={t('billing.offerTitle')}
            description={t('billing.offerDescription')}
            toolbar={
                <Badge
                    className="bg-foreground text-background"
                    data-test="lifetime-offer-badge"
                >
                    {t('billing.offerBadge')}
                </Badge>
            }
            // Start on the purchase, not on the badge.
            onOpenAutoFocus={(event) => {
                event.preventDefault();
                document.getElementById('lifetime-offer-buy')?.focus();
            }}
        >
            <p
                className="flex items-baseline justify-center gap-2.5 py-2"
                data-test="lifetime-offer-price"
            >
                <span className="text-5xl font-bold tracking-tight">
                    {price}
                </span>
                <span className="text-lg text-muted-foreground">
                    {t('billing.once')}
                </span>
            </p>

            <div className="flex flex-col gap-3">
                <AuthSubmit
                    id="lifetime-offer-buy"
                    type="button"
                    processing={pending !== null}
                    onClick={() => start('lifetime')}
                    data-test="lifetime-offer-buy"
                >
                    {t('billing.buyLifetime', { price })}
                </AuthSubmit>
                <AuthFootnote className="text-xs">
                    {t('billing.oneTimePayment')}
                </AuthFootnote>
            </div>

            <Button
                asChild
                variant="ghost"
                className="h-auto rounded-2xl py-2.5 text-base font-semibold"
            >
                <Link href={home()} data-test="lifetime-offer-continue-free">
                    {t('billing.continueFree')}
                </Link>
            </Button>

            <LegalLinks />
        </FloatingCard>
    );
}
