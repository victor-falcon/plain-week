import { db, ownerOf } from '@/lib/db/database';
import { createTask } from '@/lib/db/tasks';
import type { FreeDraft, FreeSummary, MetaEntry } from '@/lib/db/types';
import {
    asFreeSummary,
    countsAsNew,
    latestSummary,
    remainingNewTasks,
    usedNewTasks,
} from './free-tier';

/**
 * A free account's weekly limit on this device (SaaS mode, no plan): the
 * local estimate read before creating a task, the limit sheet's state, and
 * the drafts it keeps. Reads and writes IndexedDB only, never the network.
 * The pure rules are in `free-tier.ts`.
 */

/** The signed-in account, as `SyncProvider` sees it. */
type FreeAccount = {
    /** The shared `account.free` prop: null with a plan, self-hosted, or a guest. */
    free: FreeSummary | null;
    /** `auth.user.created_at`: tasks made before it never count. */
    createdAt: string;
};

let account: FreeAccount | null = null;

/** Set by `SyncProvider`; null for guests and accounts without the limit. */
export function setFreeAccount(next: FreeAccount | null): void {
    account = next?.free ? next : null;
}

export type FreeEstimate = {
    summary: FreeSummary;
    remaining: number;
    used: number;
};

/**
 * The estimate for the account, on top of the freshest server summary (the
 * shared prop or the last push's `free`): null when the limit does not apply.
 */
export async function estimateFreeTier(
    free: FreeSummary | null,
    accountCreatedAt: string,
    now: Date = new Date(),
): Promise<FreeEstimate | null> {
    if (free === null) {
        return null;
    }

    const stored = await db.meta.get('free_summary');
    const summary = latestSummary([free, asFreeSummary(stored?.value)], now);

    if (summary === null) {
        return null;
    }

    const entries = (await db.outbox.toArray()).filter(
        (entry) => entry.new_record === true,
    );
    const tasks = await db.tasks.bulkGet(entries.map((entry) => entry.task_id));
    const seriesIds = new Set(
        (await db.tasks
            .where('recurrence.type')
            .anyOf('daily', 'weekly', 'monthly')
            .primaryKeys()) as string[],
    );
    const pendingNew = tasks.filter(
        (task, i) =>
            task !== undefined &&
            countsAsNew(task, entries[i], accountCreatedAt, seriesIds),
    ).length;

    return {
        summary,
        remaining: remainingNewTasks(summary, pendingNew, now),
        used: usedNewTasks(summary, pendingNew, now),
    };
}

/**
 * Whether the account may create one more task. When it may not, the limit
 * sheet opens and `draft`, if given (a typed task), is kept and created once
 * the account has a plan. Always true for guests, self-hosted instances and
 * accounts with a plan. The server stays the enforcer: two tasks made at
 * once may both pass here, and the second is then `limited` by the push.
 */
export async function allowsNewTask(draft: FreeDraft | null): Promise<boolean> {
    if (account === null) {
        return true;
    }

    const estimate = await estimateFreeTier(account.free, account.createdAt);

    if (estimate === null || estimate.remaining > 0) {
        return true;
    }

    if (draft !== null) {
        await saveDraft(draft);
    }

    limitSheetStore.open({
        kept: draft && { text: draft.text, how: 'draft' },
        summary: estimate.summary,
    });

    return false;
}

function draftsOf(entry: MetaEntry | undefined): FreeDraft[] {
    return Array.isArray(entry?.value)
        ? entry.value.filter(
              (draft): draft is FreeDraft =>
                  typeof draft === 'object' && draft !== null,
          )
        : [];
}

function sameDraft(a: FreeDraft, b: FreeDraft): boolean {
    return a.text === b.text && a.date === b.date && a.time === b.time;
}

/**
 * Keeps a task the limit refused, until the account gets a plan or the limit
 * comes back. Typing the same task again keeps it once.
 */
export async function saveDraft(draft: FreeDraft): Promise<void> {
    await db.transaction('rw', db.meta, async () => {
        const drafts = draftsOf(await db.meta.get('free_drafts'));

        if (!drafts.some((kept) => sameDraft(kept, draft))) {
            await db.meta.put({
                key: 'free_drafts',
                value: [...drafts, draft],
            });
        }
    });
}

/** How many drafts are kept (logout warns before discarding them). */
export async function draftCount(): Promise<number> {
    return draftsOf(await db.meta.get('free_drafts')).length;
}

/**
 * The kept drafts become tasks: all of them once the account has a plan
 * (`limit` undefined), or as many as the free limit has room for again
 * (`limit`, the estimate's `remaining`). One transaction (all or none), and
 * only when the local data is this user's: a previous user's drafts are
 * wiped by the engine's claim, never created here. Resolves with how many
 * were created.
 */
export function createDrafts(
    userId: string | number,
    limit?: number,
): Promise<number> {
    return db.transaction('rw', db.tasks, db.outbox, db.meta, async () => {
        const [owner, entry] = await db.meta.bulkGet([
            'user_id',
            'free_drafts',
        ]);
        const drafts = draftsOf(entry);

        if (
            drafts.length === 0 ||
            owner === undefined ||
            ownerOf(owner) !== String(userId)
        ) {
            return 0;
        }

        const due = drafts.slice(0, limit ?? drafts.length);
        const left = drafts.slice(due.length);

        for (const draft of due) {
            await createTask(draft);
        }

        if (left.length === 0) {
            await db.meta.delete('free_drafts');
        } else {
            await db.meta.put({ key: 'free_drafts', value: left });
        }

        return due.length;
    });
}

/**
 * A free account: creates the drafts the limit has room for again (the week
 * started over, or new tasks not pushed yet were deleted).
 */
export async function createDraftsWithinLimit(
    userId: string | number,
): Promise<number> {
    if (account === null || (await draftCount()) === 0) {
        return 0;
    }

    const estimate = await estimateFreeTier(account.free, account.createdAt);

    return estimate !== null && estimate.remaining > 0
        ? createDrafts(userId, estimate.remaining)
        : 0;
}

export type LimitSheetState = {
    /**
     * The task the sheet is about: kept as a draft (`draft`), or made on this
     * device and held back from sync by the server's limit (`held`). Null
     * when nothing was kept (Duplicate).
     */
    kept: { text: string; how: 'draft' | 'held' } | null;
    summary: FreeSummary;
};

const listeners = new Set<() => void>();
let sheet: LimitSheetState | null = null;

function setSheet(next: LimitSheetState | null) {
    sheet = next;
    listeners.forEach((listener) => listener());
}

/** Whether the limit sheet is open, and with what: an external store. */
export const limitSheetStore = {
    subscribe: (listener: () => void) => {
        listeners.add(listener);

        return () => {
            listeners.delete(listener);
        };
    },
    get: () => sheet,
    open: (state: LimitSheetState) => setSheet(state),
    close: () => setSheet(null),
};

/**
 * A push was refused over the limit (`limited`): the estimate let the task
 * through, but the server counted more (another device, a clock off). The
 * task stays on this device and syncs once the account has a plan or the
 * week is over; the sheet says so with its text.
 */
export async function openForLimited(ids: string[]): Promise<void> {
    if (account === null || sheet !== null) {
        return;
    }

    const [task] = await db.tasks.bulkGet(ids.slice(0, 1));
    const estimate = await estimateFreeTier(account.free, account.createdAt);

    if (estimate !== null) {
        limitSheetStore.open({
            kept: task ? { text: task.text, how: 'held' } : null,
            summary: estimate.summary,
        });
    }
}
