import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useState, useSyncExternalStore } from 'react';
import { CelebrationCard } from '@/components/billing/celebration-card';
import type { Celebration } from '@/components/billing/celebration-card';
import { LandingCard } from '@/components/landing/landing-card';
import { McpAnnouncementDialog } from '@/components/mcp-announcement/mcp-announcement-card';
import {
    installAppStore,
    isDesktopBrowser,
    isReachableFromPhone,
} from '@/lib/install-app';
import { t } from '@/lib/i18n';
import { chosenPlan, forgetChosenPlan, landingStore } from '@/lib/landing';
import { mcpAnnouncementStore } from '@/lib/mcp-announcement';
import { plans } from '@/routes/billing';

/**
 * The planner itself is the persistent `PlannerLayout` (see `app.tsx`), so
 * the sign-in, sign-up and plan pages can float over it without remounting
 * it; this page sets the title and, in SaaS mode, floats the landing card
 * over a guest's planner until they press "Start now". At most one card opens
 * by itself per page load, in this order: the landing card (guests, SaaS),
 * the celebration after a payment (flashed by the server, SaaS), then the
 * one-time MCP announcement (signed in, MCP on), then the "Install
 * the mobile app" card (a desktop's first visit). A card that loses its turn
 * waits for the next load, and none opens over a task from a `?task=` link.
 * A plan picked on the landing card may open the plan choice first
 * (`useResumeChosenPlan`).
 */
/**
 * A plan the guest picked on the landing card: once they have an account
 * without a paid plan (signing up lands on the planner, free), opens the plan
 * choice on it; the plan choice then forgets it. An account that already has
 * a plan just forgets it. Not over a task from a `?task=` link.
 */
function useResumeChosenPlan(signedIn: boolean, hasAccess: boolean) {
    useEffect(() => {
        if (!signedIn || chosenPlan() === null) {
            return;
        }

        if (hasAccess) {
            forgetChosenPlan();
        } else if (!new URLSearchParams(window.location.search).has('task')) {
            router.visit(plans());
        }
    }, [signedIn, hasAccess]);
}

export default function Planner() {
    const { props, flash } = usePage();
    const { auth, saas, mcp, account } = props;
    const celebration = flash?.celebration as Celebration | undefined;
    // The flash it was closed for: a later payment's flash shows again.
    const [celebrated, setCelebrated] = useState<Celebration>();
    const showCelebration =
        celebration !== undefined && celebration !== celebrated;
    const dismissed = useSyncExternalStore(
        landingStore.subscribe,
        landingStore.isDismissed,
        landingStore.isDismissed,
    );
    const signedIn = Boolean(auth.user);
    const mcpEnabled = mcp?.enabled ?? false;
    const showLanding = (saas?.enabled ?? false) && !signedIn && !dismissed;
    // No account prop (self-hosted, guests): nothing to pay for.
    const hasAccess = account?.hasAccess ?? true;

    useEffect(() => {
        if (showLanding || showCelebration) {
            mcpAnnouncementStore.deferToNextLoad();
            installAppStore.deferToNextLoad();

            return;
        }

        // Runs before the layout's `useTaskLink` effect clears the param.
        const opensTask = new URLSearchParams(window.location.search).has(
            'task',
        );

        if (opensTask) {
            return;
        }

        if (signedIn && mcpEnabled && mcpAnnouncementStore.openOnce()) {
            installAppStore.deferToNextLoad();

            return;
        }

        if (isDesktopBrowser() && isReachableFromPhone()) {
            installAppStore.openOnce();
        }
    }, [showLanding, showCelebration, signedIn, mcpEnabled]);

    useResumeChosenPlan(signedIn, hasAccess);

    return (
        <>
            <Head title={t('planner.pageTitle')} />
            {showLanding && <LandingCard />}
            {showCelebration && (
                <CelebrationCard
                    celebration={celebration}
                    onClose={() => setCelebrated(celebration)}
                />
            )}
            <McpAnnouncementDialog />
        </>
    );
}
