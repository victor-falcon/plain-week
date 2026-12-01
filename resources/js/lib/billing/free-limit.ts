import { db } from '@/lib/db/database';
import { createTask } from '@/lib/db/tasks';
import type { FreeDraft, FreeSummary, MetaEntry } from '@/lib/db/types';
import {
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
    const stored = await db.meta.get('free_summary');
    const summary = latestSummary(
        free,
        stored?.value as FreeSummary | undefined,
    );

    if (free === null || summary === null) {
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
 * Whether the account may create one more task. When it may not, `draft` is
 * kept (created once the account has a plan) and the limit sheet opens.
 * Always true for guests, self-hosted instances and accounts with a plan.
 */
export async function allowsNewTask(draft: FreeDraft): Promise<boolean> {
    if (account === null) {
        return true;
    }

    const estimate = await estimateFreeTier(account.free, account.createdAt);

    if (estimate === null || estimate.remaining > 0) {
        return true;
    }

    await saveDraft(draft);
    limitSheetStore.open({ draft: draft.text, summary: estimate.summary });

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

/** Keeps a task the limit refused, until the account gets a plan. */
export async function saveDraft(draft: FreeDraft): Promise<void> {
    await db.transaction('rw', db.meta, async () => {
        const drafts = draftsOf(await db.meta.get('free_drafts'));

        await db.meta.put({ key: 'free_drafts', value: [...drafts, draft] });
    });
}

/**
 * The account has a plan: the kept drafts become tasks. Resolves with how
 * many were created.
 */
export async function createDrafts(): Promise<number> {
    const drafts = await db.transaction('rw', db.meta, async () => {
        const kept = draftsOf(await db.meta.get('free_drafts'));

        await db.meta.delete('free_drafts');

        return kept;
    });

    for (const draft of drafts) {
        await createTask(draft);
    }

    return drafts.length;
}

export type LimitSheetState = {
    /** The text of the task kept as a draft, or null. */
    draft: string | null;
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
            draft: task?.text ?? null,
            summary: estimate.summary,
        });
    }
}
