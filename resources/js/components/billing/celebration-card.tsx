import { usePage } from '@inertiajs/react';
import { Bell, PartyPopper } from 'lucide-react';
import { AuthSubmit } from '@/components/auth/auth-form';
import { FloatingCard } from '@/components/floating-card';
import { t } from '@/lib/i18n';
import type { Plan } from '@/types';

/** What the server flashes after a payment (`BillingController::celebrate`). */
export type Celebration = {
    /** Null only if the plan could not be told yet. */
    plan: Plan | null;
};

function planName(plan: Plan): string {
    switch (plan) {
        case 'monthly':
            return t('billing.monthly');
        case 'weekly':
            return t('billing.weekly');
        case 'lifetime':
            return t('billing.lifetime');
    }
}

/** The first word of the account's name ("Lucía" for "Lucía Pérez"). */
export function firstName(name: string | undefined): string {
    return name?.trim().split(/\s+/)[0] ?? '';
}

/**
 * The celebration after a successful payment (SaaS mode), floated over the
 * planner once: the plan is active and the week syncs, then the next step
 * (a time on a task gets a reminder, while this instance has Web Push) and
 * the way back to the week. The server flashes it on the page after the
 * payment, so it never shows again on a reload.
 */
export function CelebrationCard({
    celebration,
    onClose,
}: {
    celebration: Celebration;
    onClose: () => void;
}) {
    const { auth, notifications } = usePage().props;
    const name = firstName(auth.user?.name);

    return (
        <FloatingCard
            title={
                name === ''
                    ? t('billing.celebrationTitleNoName')
                    : t('billing.celebrationTitle', { name })
            }
            description={
                celebration.plan === null
                    ? t('billing.celebrationDescriptionNoPlan')
                    : t('billing.celebrationDescription', {
                          plan: planName(celebration.plan),
                      })
            }
            onClose={onClose}
            hideCloseButton
            className="text-center"
            descriptionClassName="text-base"
            icon={
                <span
                    aria-hidden
                    className="mx-auto flex size-20 animate-in items-center justify-center rounded-full bg-foreground text-background duration-500 zoom-in-50 motion-reduce:animate-none"
                >
                    <PartyPopper className="size-9" />
                </span>
            }
            onOpenAutoFocus={(event) => {
                event.preventDefault();
                document.getElementById('celebration-close')?.focus();
            }}
        >
            {notifications?.enabled && (
                <div
                    className="flex flex-col gap-2 text-start"
                    data-test="celebration-next-step"
                >
                    <p className="px-1 text-xs font-semibold tracking-wide text-muted-foreground uppercase">
                        {t('billing.nextStep')}
                    </p>
                    <p className="flex items-center gap-3 rounded-2xl bg-muted px-4 py-3.5">
                        <span className="flex size-7 shrink-0 items-center justify-center rounded-full bg-background">
                            <Bell className="size-4" aria-hidden />
                        </span>
                        {t('billing.nextStepReminder')}
                    </p>
                </div>
            )}

            <AuthSubmit
                id="celebration-close"
                type="button"
                onClick={onClose}
                data-test="celebration-close"
            >
                {t('billing.goToMyWeek')}
            </AuthSubmit>
        </FloatingCard>
    );
}
