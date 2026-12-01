import { Link, usePage } from '@inertiajs/react';
import { useLiveQuery } from 'dexie-react-hooks';
import { useState, useSyncExternalStore } from 'react';
import type { Offers } from '@/components/billing/offers';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    Dialog,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { RadioGroup, RadioGroupItem } from '@/components/ui/radio-group';
import { Spinner } from '@/components/ui/spinner';
import { useCheckout } from '@/hooks/use-checkout';
import { usePlanPrices } from '@/hooks/use-plan-prices';
import { limitSheetStore } from '@/lib/billing/free-limit';
import type { LimitSheetState } from '@/lib/billing/free-limit';
import { monthlySavingPercent } from '@/lib/billing/free-tier';
import { db } from '@/lib/db/database';
import { intlLocale, t } from '@/lib/i18n';
import { startOfWeek } from '@/lib/planner/week';
import { plans } from '@/routes/billing';
import type { Plan } from '@/types';

const WEEK_MS = 7 * 24 * 60 * 60 * 1000;

/** Tasks marked done since this Monday (local time), on this device. */
function countCompletedThisWeek(): Promise<number> {
    const since = startOfWeek(new Date()).getTime();

    return db.tasks
        .filter(
            (task) =>
                task.done &&
                task.deleted_at === null &&
                task.done_at !== null &&
                Date.parse(task.done_at) >= since,
        )
        .count();
}

/** Whole weeks since the account was made, at least one. */
function weeksPlanning(createdAt: string | undefined): number {
    const created = createdAt ? Date.parse(createdAt) : Number.NaN;

    return Number.isNaN(created)
        ? 1
        : Math.max(1, Math.ceil((Date.now() - created) / WEEK_MS));
}

/** "Monday, December 7": when the week's limit starts over. */
function formatReset(resetsAt: string): string {
    return new Intl.DateTimeFormat(intlLocale(), {
        weekday: 'long',
        day: 'numeric',
        month: 'long',
    }).format(new Date(resetsAt));
}

type PlanChoice = {
    plan: Plan;
    name: string;
    line: string;
    cta: string;
    badge?: string;
};

function planChoices(offers: Offers): PlanChoice[] {
    const { weekly, monthly, lifetime } = offers;
    const saving = monthly
        ? monthlySavingPercent(weekly.price, monthly.price)
        : null;

    return [
        ...(monthly
            ? [
                  {
                      plan: 'monthly' as const,
                      name: t('billing.monthly'),
                      line: `${monthly.price} ${t('billing.perMonth')} · ${t('billing.limitMonthlyNote')}`,
                      cta: t('billing.subscribeMonthly', {
                          price: monthly.price,
                      }),
                      badge:
                          saving === null
                              ? undefined
                              : t('billing.savePercent', { percent: saving }),
                  },
              ]
            : []),
        {
            plan: 'weekly',
            name: t('billing.weekly'),
            line: `${weekly.price} ${t('billing.perWeek')} · ${t('billing.limitWeeklyNote')}`,
            cta: t('billing.subscribeWeekly', { price: weekly.price }),
        },
        {
            plan: 'lifetime',
            name: t('billing.lifetime'),
            line: `${lifetime.price} · ${t('billing.limitLifetimeNote')}`,
            cta: t('billing.buyLifetime', { price: lifetime.price }),
        },
    ];
}

function Stat({ value, label }: { value: number; label: string }) {
    return (
        <div className="flex flex-1 flex-col gap-0.5 rounded-xl bg-muted px-4 py-3">
            <span className="text-2xl font-bold tracking-tight">{value}</span>
            <span className="text-sm text-muted-foreground">{label}</span>
        </div>
    );
}

function PlanOption({ choice }: { choice: PlanChoice }) {
    const id = `limit-plan-${choice.plan}`;

    return (
        <label
            htmlFor={id}
            data-test={id}
            className="flex cursor-pointer items-center gap-3 rounded-xl border-2 border-border px-4 py-3 transition-colors hover:border-foreground/40 has-data-checked:border-foreground"
        >
            <RadioGroupItem id={id} value={choice.plan} />
            <span className="flex grow flex-col gap-0.5">
                <span className="flex items-center gap-2 font-semibold">
                    {choice.name}
                    {choice.badge && (
                        <Badge className="bg-foreground text-background">
                            {choice.badge}
                        </Badge>
                    )}
                </span>
                <span className="text-sm text-muted-foreground">
                    {choice.line}
                </span>
            </span>
        </label>
    );
}

function LimitSheetContent({ state }: { state: LimitSheetState }) {
    const { auth } = usePage().props;
    const offers = usePlanPrices();
    const choices =
        offers === null || offers === 'unavailable' ? [] : planChoices(offers);
    const [picked, setPicked] = useState<Plan | null>(null);
    const plan = picked ?? choices[0]?.plan ?? null;
    const choice = choices.find((option) => option.plan === plan);
    const completed = useLiveQuery(countCompletedThisWeek, [], 0);
    const { start, pending } = useCheckout();
    const date = formatReset(state.summary.resetsAt);
    const weeks = weeksPlanning(auth.user?.created_at);

    return (
        <DialogContent
            className="max-h-[calc(100dvh-2rem)] overflow-y-auto sm:max-w-md"
            data-test="limit-sheet"
        >
            <DialogHeader>
                <DialogTitle>
                    {t('billing.limitTitle', {
                        limit: state.summary.weeklyLimit,
                    })}
                </DialogTitle>
                <DialogDescription>
                    {state.kept === null
                        ? t('billing.limitResets', { date })
                        : t(
                              state.kept.how === 'draft'
                                  ? 'billing.limitDraft'
                                  : 'billing.limitHeld',
                              { text: state.kept.text, date },
                          )}
                </DialogDescription>
            </DialogHeader>

            <div className="flex gap-3">
                <Stat
                    value={completed}
                    label={t('billing.limitCompleted', { count: completed })}
                />
                <Stat
                    value={weeks}
                    label={t('billing.limitWeeks', { count: weeks })}
                />
            </div>

            {offers === 'unavailable' && (
                <p className="text-sm text-muted-foreground">
                    {t('billing.limitPlansUnavailable')}
                </p>
            )}

            {choices.length > 0 && (
                <RadioGroup
                    value={plan ?? undefined}
                    onValueChange={(value) => setPicked(value as Plan)}
                    aria-label={t('billing.plan')}
                    className="gap-2"
                >
                    {choices.map((option) => (
                        <PlanOption key={option.plan} choice={option} />
                    ))}
                </RadioGroup>
            )}

            <DialogFooter className="flex-col gap-2 sm:flex-col">
                {offers === 'unavailable' && (
                    <Button size="lg" asChild>
                        <Link href={plans()}>{t('billing.seePlans')}</Link>
                    </Button>
                )}
                {choice && (
                    <Button
                        size="lg"
                        disabled={pending !== null}
                        onClick={() => start(choice.plan)}
                        data-test="limit-checkout"
                    >
                        {pending !== null && <Spinner />}
                        {choice.cta}
                    </Button>
                )}
                <Button
                    variant="ghost"
                    size="lg"
                    onClick={limitSheetStore.close}
                    data-test="limit-not-now"
                >
                    {t('billing.notNowButton')}
                </Button>
            </DialogFooter>
        </DialogContent>
    );
}

/**
 * The limit sheet (SaaS mode, a free account): opened when a new task would
 * go over the weekly limit (`allowsNewTask`) or a push was refused over it.
 * Says the task was kept (as a draft, or held back from sync) and when the
 * limit starts over, what the
 * user achieved this week, and offers the three plans (Monthly first and
 * preselected); "Not now" and the close button keep the draft.
 */
export function LimitSheet() {
    const state = useSyncExternalStore(
        limitSheetStore.subscribe,
        limitSheetStore.get,
        limitSheetStore.get,
    );

    return (
        <Dialog
            open={state !== null}
            onOpenChange={(open) => !open && limitSheetStore.close()}
        >
            {state && <LimitSheetContent state={state} />}
        </Dialog>
    );
}
