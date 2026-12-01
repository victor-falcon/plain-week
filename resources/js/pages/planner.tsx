import { Head, router, usePage } from '@inertiajs/react';
import { useEffect, useSyncExternalStore } from 'react';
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
 * then the one-time MCP announcement (signed in, MCP on), then the "Install
 * the mobile app" card (a desktop's first visit). A card that loses its turn
 * waits for the next load, and none opens over a task from a `?task=` link.
 * Before any of them: a plan the guest picked on the landing card opens the
 * plan choice once they have an account without a paid plan (signing up
 * lands on the planner, free).
 */
export default function Planner() {
    const { auth, saas, mcp, account } = usePage().props;
    const dismissed = useSyncExternalStore(
        landingStore.subscribe,
        landingStore.isDismissed,
        landingStore.isDismissed,
    );
    const signedIn = Boolean(auth.user);
    const mcpEnabled = mcp?.enabled ?? false;
    const showLanding = (saas?.enabled ?? false) && !signedIn && !dismissed;
    const hasAccess = account?.hasAccess ?? true;

    useEffect(() => {
        if (showLanding) {
            mcpAnnouncementStore.deferToNextLoad();
            installAppStore.deferToNextLoad();

            return;
        }

        // Runs before the layout's `useTaskLink` effect clears the param.
        const opensTask = new URLSearchParams(window.location.search).has(
            'task',
        );

        if (signedIn && chosenPlan() !== null) {
            if (hasAccess) {
                forgetChosenPlan();
            } else {
                // The plan choice preselects it, then forgets it.
                router.visit(plans());

                return;
            }
        }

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
    }, [showLanding, signedIn, mcpEnabled, hasAccess]);

    return (
        <>
            <Head title={t('planner.pageTitle')} />
            {showLanding && <LandingCard />}
            <McpAnnouncementDialog />
        </>
    );
}
