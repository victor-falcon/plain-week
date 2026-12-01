import { Head, Link, router, usePoll } from '@inertiajs/react';
import { Check } from 'lucide-react';
import { useEffect, useState } from 'react';
import type { ReactNode } from 'react';
import { AuthFootnote, AuthSubmit } from '@/components/auth/auth-form';
import { LegalLinks } from '@/components/billing/legal-links';
import { monthlySavingBadge } from '@/components/billing/offers';
import { LifetimeOfferCard } from '@/components/billing/lifetime-offer-card';
import type { Offers } from '@/components/billing/offers';
import {
    PromotionCodeField,
    usePromotionCode,
} from '@/components/billing/promotion-code';
import { FloatingCard } from '@/components/floating-card';
import { Alert, AlertDescription, AlertTitle } from '@/components/ui/alert';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import { useCheckout } from '@/hooks/use-checkout';
import { useLogout } from '@/hooks/use-logout';
import { useSavedTaskCount } from '@/hooks/use-saved-task-count';
import { chosenPlan, forgetChosenPlan } from '@/lib/landing';
import { home } from '@/routes';
import type { Plan } from '@/types';
import { t } from '@/lib/i18n';

type Props = {
    plans: Offers;
    processing: boolean;
    /** The one-time Lifetime offer after "Continue free" was already shown to this account. */
    lifetimeOfferSeen: boolean;
};

const POLL_LIMIT_MS = 60_000;

/**
 * Polls until Stripe confirms the payment (the server then redirects to the
 * planner), for a minute at most: a delayed payment method can take days.
 */
function ProcessingNotice() {
    const { stop } = usePoll(2000);
    const [timedOut, setTimedOut] = useState(false);

    useEffect(() => {
        const timer = setTimeout(() => {
            stop();
            setTimedOut(true);
        }, POLL_LIMIT_MS);

        return () => clearTimeout(timer);
    }, [stop]);

    return timedOut ? (
        <Alert>
            <AlertTitle>{t('billing.paymentStillConfirming')}</AlertTitle>
            <AlertDescription>
                {t('billing.paymentStillConfirmingDescription')}
            </AlertDescription>
        </Alert>
    ) : (
        <Alert>
            <Spinner />
            <AlertTitle>{t('billing.confirmingPayment')}</AlertTitle>
            <AlertDescription>
                {t('billing.confirmingPaymentDescription')}
            </AlertDescription>
        </Alert>
    );
}

/** One plan as a selectable card. */
function PlanOption({
    value,
    name,
    note,
    price,
    priceNote,
    badge,
}: {
    value: Plan;
    name: string;
    note: string;
    price: string;
    /** Under the price: the regular price (struck through) or the period. */
    priceNote: ReactNode;
    badge?: string;
}) {
    const id = `plan-${value}`;

    return (
        <label
            htmlFor={id}
            data-test={id}
            className="relative flex cursor-pointer items-start gap-3 rounded-2xl border-2 border-border p-4 transition-colors hover:border-foreground/40 has-data-checked:border-foreground"
        >
            <RadioGroupItem id={id} value={value} className="mt-1 size-4.5" />
            <span className="flex grow flex-col gap-1">
                <span className="font-semibold">{name}</span>
                <span className="text-sm text-muted-foreground">{note}</span>
            </span>
            <span className="text-end">
                <span className="block text-2xl font-bold tracking-tight">
                    {price}
                </span>
                <span className="text-sm text-muted-foreground">
                    {priceNote}
                </span>
            </span>
            {badge && (
                <Badge className="absolute start-4 -top-2.5 bg-foreground text-background">
                    {badge}
                </Badge>
            )}
        </label>
    );
}

/** What every paid plan adds to a free account. */
function Features() {
    return (
        <ul className="flex flex-col gap-2 px-0.5 text-sm">
            {[
                t('billing.featureUnlimited'),
                t('billing.featureSync'),
                t('billing.featureIntegrations'),
            ].map((feature) => (
                <li key={feature} className="flex items-center gap-2.5">
                    <Check className="size-4 shrink-0" aria-hidden />
                    {feature}
                </li>
            ))}
        </ul>
    );
}

/** The button's text: the plan, its price and its period. */
function checkoutLabel(plan: Plan, price: string | undefined): string {
    if (price === undefined) {
        return t('common.continue');
    }

    switch (plan) {
        case 'monthly':
            return t('billing.subscribeMonthly', { price });
        case 'weekly':
            return t('billing.subscribeWeekly', { price });
        case 'lifetime':
            return t('billing.buyLifetime', { price });
    }
}

/** Under the button: how the plan renews (what app stores ask every paywall to say). */
function renewalNote(plan: Plan): string {
    switch (plan) {
        case 'monthly':
            return t('billing.renewsMonthly');
        case 'weekly':
            return t('billing.renewsWeekly');
        case 'lifetime':
            return t('billing.oneTimePayment');
    }
}

/**
 * The first plan selected: the one picked on the landing card before signing
 * up, otherwise Monthly, or Weekly until Monthly has a price.
 */
function initialPlan(plans: Offers): Plan {
    const chosen = chosenPlan();

    const offered = chosen === 'monthly' ? Boolean(plans.monthly) : true;

    if (chosen && offered) {
        return chosen;
    }

    return plans.monthly ? 'monthly' : 'weekly';
}

/**
 * The paywall (SaaS mode), like the native apps' plans step: Monthly
 * (recommended) or Weekly, and a visible way out to the free account
 * ("Continue free", back to the planner). Lifetime is not offered here: the
 * first "Continue free" of an account opens the one-time Lifetime offer
 * instead of the planner. A floating card over the planner; guests never
 * see it.
 */
export default function Plans({ plans, processing, lifetimeOfferSeen }: Props) {
    const { lifetime, weekly, monthly, featured } = plans;
    // Read once: the plan picked on the landing card is forgotten on opening.
    const [plan, setPlan] = useState<Plan>(() => initialPlan(plans));
    const { start, pending } = useCheckout();
    const planPrice = (plan === 'monthly' ? monthly : plans[plan])?.price;
    const promotion = usePromotionCode();
    const logOut = useLogout();
    const savedTasks = useSavedTaskCount();
    const applied = promotion.appliedTo(plan);
    const [offering, setOffering] = useState(false);

    /**
     * The code shown on the landing card comes typed in on its plan (the
     * server still checks it) and goes away on the other one, until the user
     * edits the field: then it is their code.
     */
    const followFeaturedCode = (next: Plan): boolean => {
        if (!featured || promotion.edited) {
            return false;
        }

        if (next === featured.plan) {
            promotion.prefill(featured.code, next);
        } else {
            promotion.clear();
        }

        return true;
    };

    useEffect(() => {
        forgetChosenPlan();
        followFeaturedCode(plan);
        // Once, on opening: later changes follow the plan choice.
        // eslint-disable-next-line react-hooks/exhaustive-deps
    }, []);

    const choose = (next: Plan) => {
        setPlan(next);

        // A code applies to one plan: check it again for the new one.
        if (!followFeaturedCode(next) && promotion.checked) {
            promotion.apply(next);
        }
    };

    const continueToPayment = () =>
        start(plan, {
            code: promotion.typed,
            onError: (errors) => {
                if (errors.code) {
                    promotion.setError(errors.code);
                }
            },
        });

    if (offering) {
        return (
            <>
                <Head title={t('billing.offerTitle')} />
                <LifetimeOfferCard price={lifetime.price} />
            </>
        );
    }

    return (
        <>
            <Head title={t('billing.choosePlanTitle')} />

            <FloatingCard
                title={t('billing.plansTitle')}
                description={
                    // Nothing while the first local read is in progress, so the count never flashes in.
                    savedTasks === undefined
                        ? undefined
                        : savedTasks > 0
                          ? t('billing.plansDescription', {
                                count: savedTasks,
                            })
                          : t('billing.plansDescriptionEmpty')
                }
                // Start on the chosen plan, not on "Log out".
                onOpenAutoFocus={(event) => {
                    event.preventDefault();
                    document.getElementById(`plan-${plan}`)?.focus();
                }}
                toolbar={
                    <Button
                        variant="link"
                        size="sm"
                        className="ms-auto h-auto px-0 text-muted-foreground"
                        onClick={logOut}
                        data-test="logout-button"
                    >
                        {t('auth.logOut')}
                    </Button>
                }
            >
                {processing && <ProcessingNotice />}

                <RadioGroup
                    value={plan}
                    onValueChange={(value) => choose(value as Plan)}
                    aria-label={t('billing.plan')}
                    className="gap-4 pt-1"
                >
                    {monthly && (
                        <PlanOption
                            value="monthly"
                            name={t('billing.monthly')}
                            note={t('billing.monthlyNote')}
                            price={monthly.price}
                            priceNote={t('billing.perMonth')}
                            badge={monthlySavingBadge(plans)}
                        />
                    )}
                    <PlanOption
                        value="weekly"
                        name={t('billing.weekly')}
                        note={t('billing.weeklyNote')}
                        price={weekly.price}
                        priceNote={t('billing.perWeek')}
                    />
                </RadioGroup>

                <Features />

                <PromotionCodeField state={promotion} plan={plan} />

                <div className="flex flex-col gap-3">
                    <AuthSubmit
                        type="button"
                        processing={pending !== null}
                        onClick={continueToPayment}
                        data-test="checkout-button"
                    >
                        {applied?.free
                            ? t('common.continue')
                            : checkoutLabel(plan, applied?.price ?? planPrice)}
                    </AuthSubmit>
                    <AuthFootnote className="text-xs" data-test="renewal-note">
                        {applied?.free
                            ? t('billing.nothingToPay')
                            : renewalNote(plan)}
                    </AuthFootnote>
                </div>

                <Button
                    asChild
                    variant="ghost"
                    className="h-auto flex-col gap-0.5 rounded-2xl py-2.5"
                >
                    <Link
                        href={home()}
                        data-test="continue-free"
                        onClick={(event) => {
                            // The first time, the Lifetime offer opens instead of the planner.
                            if (!lifetimeOfferSeen) {
                                event.preventDefault();
                                setOffering(true);
                                // Also in this page's history entry: Back to it never offers twice.
                                router.replaceProp('lifetimeOfferSeen', true);
                            }
                        }}
                    >
                        <span className="text-base font-semibold">
                            {t('billing.continueFree')}
                        </span>
                        <span className="text-xs font-normal text-muted-foreground">
                            {t('billing.freeTierLimit')}
                        </span>
                    </Link>
                </Button>

                <LegalLinks />
            </FloatingCard>
        </>
    );
}
