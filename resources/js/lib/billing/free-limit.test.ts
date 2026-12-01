import { afterEach, beforeEach, describe, expect, it } from 'vite-plus/test';
import { db, wipeLocalDatabase } from '@/lib/db/database';
import { createTask, setRecurrence } from '@/lib/db/tasks';
import type { FreeDraft, FreeSummary } from '@/lib/db/types';
import {
    allowsNewTask,
    createDrafts,
    createDraftsWithinLimit,
    estimateFreeTier,
    limitSheetStore,
    saveDraft,
    setFreeAccount,
} from './free-limit';

const IN_A_WEEK = new Date(Date.now() + 7 * 24 * 3600 * 1000).toISOString();

function summary(createdThisWeek: number): FreeSummary {
    return { weeklyLimit: 5, createdThisWeek, resetsAt: IN_A_WEEK };
}

const draft: FreeDraft = {
    text: 'Buy tickets',
    date: '2026-12-02',
    time: null,
    color: 'none',
};

/** The account was made a minute ago: earlier tasks are a guest's. */
const accountCreatedAt = new Date(Date.now() - 60_000).toISOString();

beforeEach(async () => {
    await wipeLocalDatabase();
    limitSheetStore.close();
});

afterEach(() => setFreeAccount(null));

describe('estimateFreeTier', () => {
    it('adds the tasks made here that the server has not seen', async () => {
        await createTask({ text: 'A', date: '2026-12-02' });
        await createTask({ text: 'B', date: '2026-12-02' });

        const estimate = await estimateFreeTier(summary(1), accountCreatedAt);

        expect(estimate).toMatchObject({ used: 3, remaining: 2 });
    });

    it('never counts tasks made before the account existed', async () => {
        const guest = await createTask({ text: 'Guest', date: '2026-12-02' });

        await db.tasks.update(guest.id, {
            created_at: '2020-01-01T00:00:00.000Z',
        });

        const estimate = await estimateFreeTier(summary(0), accountCreatedAt);

        expect(estimate?.used).toBe(0);
    });

    it('counts a new series once and never its occurrences edited here', async () => {
        const task = await createTask({ text: 'Gym', date: '2026-12-02' });

        await setRecurrence(task.id, { type: 'weekly', weekdays: [3] });

        const estimate = await estimateFreeTier(summary(0), accountCreatedAt);

        expect(estimate?.used).toBe(1);
    });

    it('takes the freshest summary: the last push or the page props', async () => {
        await db.meta.put({ key: 'free_summary', value: summary(4) });

        const estimate = await estimateFreeTier(summary(2), accountCreatedAt);

        expect(estimate?.remaining).toBe(1);
    });

    it('does not apply without a free account', async () => {
        expect(await estimateFreeTier(null, accountCreatedAt)).toBeNull();
    });
});

describe('allowsNewTask', () => {
    it('always allows guests and accounts with a plan', async () => {
        setFreeAccount(null);

        expect(await allowsNewTask(draft)).toBe(true);

        setFreeAccount({ free: null, createdAt: accountCreatedAt });

        expect(await allowsNewTask(draft)).toBe(true);
    });

    it('allows tasks while the estimate has room', async () => {
        setFreeAccount({ free: summary(4), createdAt: accountCreatedAt });

        expect(await allowsNewTask(draft)).toBe(true);
        expect(limitSheetStore.get()).toBeNull();
    });

    it('keeps a draft and opens the limit sheet at the limit', async () => {
        setFreeAccount({ free: summary(4), createdAt: accountCreatedAt });
        await createTask({ text: 'Fifth', date: '2026-12-02' });

        expect(await allowsNewTask(draft)).toBe(false);
        expect(limitSheetStore.get()).toEqual({
            kept: { text: 'Buy tickets', how: 'draft' },
            summary: summary(4),
        });
        expect((await db.meta.get('free_drafts'))?.value).toEqual([draft]);
    });
});

describe('createDrafts', () => {
    it('creates the kept drafts once, as tasks', async () => {
        await db.meta.put({ key: 'user_id', value: '7' });
        await db.meta.put({ key: 'free_drafts', value: [draft] });

        expect(await createDrafts(7)).toBe(1);
        expect(await createDrafts(7)).toBe(0);

        const tasks = await db.tasks.toArray();

        expect(tasks.map((task) => task.text)).toEqual(['Buy tickets']);
        expect(await db.meta.get('free_drafts')).toBeUndefined();
    });

    it("never creates another user's drafts", async () => {
        await db.meta.put({ key: 'user_id', value: '8' });
        await db.meta.put({ key: 'free_drafts', value: [draft] });

        expect(await createDrafts(7)).toBe(0);
        expect(await db.tasks.count()).toBe(0);
    });

    it('creates as many as the free limit has room for again', async () => {
        const other = { ...draft, text: 'Call the bank' };

        await db.meta.put({ key: 'user_id', value: '7' });
        await db.meta.put({ key: 'free_drafts', value: [draft, other] });
        setFreeAccount({ free: summary(4), createdAt: accountCreatedAt });

        expect(await createDraftsWithinLimit(7)).toBe(1);
        expect((await db.meta.get('free_drafts'))?.value).toEqual([other]);
        expect(await createDraftsWithinLimit(7)).toBe(0);
    });

    it('keeps the same typed task once', async () => {
        await saveDraft(draft);
        await saveDraft({ ...draft });

        expect((await db.meta.get('free_drafts'))?.value).toEqual([draft]);
    });

    it('opens the sheet without keeping anything for a duplicate', async () => {
        setFreeAccount({ free: summary(5), createdAt: accountCreatedAt });

        expect(await allowsNewTask(null)).toBe(false);
        expect(limitSheetStore.get()?.kept).toBeNull();
        expect(await db.meta.get('free_drafts')).toBeUndefined();
    });
});
