import { usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import type { ReactNode } from 'react';
import {
    createDrafts,
    createDraftsWithinLimit,
    setFreeAccount,
} from '@/lib/billing/free-limit';
import { forgetEndedSession, syncEngine } from '@/lib/sync';

/**
 * Runs the background sync engine while a user is authenticated. Guests keep
 * working locally; a guest page left with a signed-out user's data clears it
 * (`forgetEndedSession`). In SaaS mode an account without a plan syncs as a
 * free account (a weekly limit on new tasks, see `lib/billing/free-limit.ts`);
 * once it has a plan, the tasks held back over the limit are pushed and the
 * limit sheet's drafts created (a free account gets them back as the limit
 * has room again). Mount it once at the planner root.
 */
export function SyncProvider({ children }: { children: ReactNode }) {
    const { auth, account } = usePage().props;
    const userId = auth?.user?.id ?? null;
    const createdAt = auth?.user?.created_at ?? null;
    const free = account?.free ?? null;
    // True with a plan, and always when SaaS mode is off.
    const hasAccess = userId !== null && (account?.hasAccess ?? true);

    useEffect(() => {
        setFreeAccount(
            userId !== null && createdAt !== null ? { free, createdAt } : null,
        );
    }, [userId, createdAt, free]);

    useEffect(() => {
        if (userId === null) {
            forgetEndedSession().catch((error: unknown) => {
                console.warn('Could not check the ended session.', error);
            });

            return;
        }

        syncEngine.start(userId);

        return () => syncEngine.stop();
    }, [userId]);

    // The limit sheet's drafts: all of them once the account has a plan (and
    // the tasks held back over the limit are pushed), or as many as the free
    // limit has room for again.
    useEffect(() => {
        if (userId === null) {
            return;
        }

        const failed = (error: unknown) =>
            console.warn('Could not create the kept drafts.', error);

        if (hasAccess) {
            syncEngine.releaseLimited().catch(failed);
            createDrafts(userId).catch(failed);
        } else {
            createDraftsWithinLimit(userId).catch(failed);
        }
    }, [userId, hasAccess, free]);

    return children;
}
