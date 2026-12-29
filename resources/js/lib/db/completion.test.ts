import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { occurrenceId } from '@/lib/recurrence/expand';
import type { Recurrence, Task } from './types';
import { db, wipeLocalDatabase } from './database';
import {
    queryNextPendingDate,
    queryRangeItems,
    queryTask,
    queryWeekTasks,
} from './queries';
import {
    carryOverTasks,
    createTask,
    createUndoLog,
    deleteTask,
    duplicateTask,
    listTasksIn,
    moveTask,
    restoreTask,
    setRecurrence,
    toggleDone,
    undoChanges,
    updateTask,
} from './tasks';

const ANCHOR = '2026-12-19';
const TODAY = '2026-12-28';
const NEXT = '2027-01-18';
const EVERY_21: Recurrence = { type: 'daily', every: 21, from: 'completion' };

/** Puts the clock at local noon of `day`. */
function at(day: string): void {
    vi.setSystemTime(new Date(`${day}T12:00:00`));
}

async function haircut(rule: Recurrence = EVERY_21): Promise<string> {
    const task = await createTask({ text: 'Haircut', date: ANCHOR });

    await setRecurrence(task.id, rule);

    return task.id;
}

/** 'text@date' (✓ done, ? projected) of everything shown, by date. */
async function shown(projectFrom?: string): Promise<string[]> {
    const items = await queryRangeItems('2026-12-01', '2027-02-28', {
        projectFrom,
    });

    return items
        .sort((a, b) => (a.date as string).localeCompare(b.date as string))
        .map(
            (item) =>
                `${item.text}${item.done ? '✓' : ''}${item.kind === 'occurrence' && item.projected ? '?' : ''}@${item.date}`,
        );
}

beforeEach(async () => {
    // Only the clock: Dexie needs real timers.
    vi.useFakeTimers({ toFake: ['Date'] });
    at(TODAY);
    await wipeLocalDatabase();
});

afterEach(() => {
    vi.useRealTimers();
});

describe('completing', () => {
    it('moves the next one to the done day + N, and back on un-complete', async () => {
        const id = await haircut();

        expect(await shown()).toEqual([`Haircut@${ANCHOR}`]);

        const done = await toggleDone(occurrenceId(id, ANCHOR));

        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            `Haircut@${NEXT}`,
        ]);
        expect(await queryNextPendingDate(done)).toBe(NEXT);
        // Nothing but the exception was written.
        expect(await db.tasks.count()).toBe(2);

        await toggleDone(done.id);

        expect(await shown()).toEqual([`Haircut@${ANCHOR}`]);
        expect(await db.tasks.count()).toBe(2);
    });

    it('has no next date when the series is over or follows the calendar', async () => {
        const over = await haircut({ ...EVERY_21, until: '2027-01-01' });
        const done = await toggleDone(occurrenceId(over, ANCHOR));

        expect(await queryNextPendingDate(done)).toBeNull();

        const scheduled = await haircut({ type: 'daily', every: 21 });

        expect(
            await queryNextPendingDate(
                await toggleDone(occurrenceId(scheduled, ANCHOR)),
            ),
        ).toBeNull();
    });
});

describe('projections', () => {
    it('are left out unless asked for', async () => {
        await haircut();

        expect(await shown()).toEqual([`Haircut@${ANCHOR}`]);
        expect(await shown(TODAY)).toEqual([
            `Haircut@${ANCHOR}`,
            `Haircut?@${NEXT}`,
            'Haircut?@2027-02-08',
        ]);
        expect((await queryWeekTasks(NEXT))[NEXT]).toEqual([]);
        expect(await listTasksIn({ date: NEXT })).toEqual([]);
    });

    it('resolve by id only as projections, and refuse every change', async () => {
        const id = occurrenceId(await haircut(), NEXT);

        expect(await queryTask(id)).toBeNull();
        expect(await queryTask(id, { projectFrom: TODAY })).toMatchObject({
            id,
            projected: true,
        });

        const changes = [
            () => toggleDone(id),
            () => updateTask(id, { text: 'X' }),
            () => updateTask(id, { text: 'X' }, { scope: 'future' }),
            () => moveTask(id, { date: TODAY }),
            () => deleteTask(id),
            () => duplicateTask(id),
            () => setRecurrence(id, null),
        ];

        for (const change of changes) {
            await expect(change()).rejects.toThrow('does not exist');
        }

        expect(await db.tasks.count()).toBe(1);
    });
});

describe('carrying over', () => {
    it('moves the overdue pending item, once, even past until', async () => {
        const id = await haircut({ ...EVERY_21, until: '2026-12-20' });

        await createTask({ text: 'Older', date: '2026-12-18' });

        expect(await carryOverTasks(TODAY)).toBe(2);
        expect(await carryOverTasks(TODAY)).toBe(0);
        expect(
            (await listTasksIn({ date: TODAY })).map((task) => task.text),
        ).toEqual(['Older', 'Haircut']);
        expect(await queryTask(occurrenceId(id, ANCHOR))).toMatchObject({
            kind: 'exception',
            date: TODAY,
            occurrence_date: ANCHOR,
        });

        // An exception that falls behind again is the same row.
        expect(await carryOverTasks('2026-12-29')).toBe(2);
        expect(await db.tasks.count()).toBe(3);
    });

    it('leaves done, Someday and scheduled ones alone', async () => {
        const done = await haircut();
        const someday = await haircut();

        await toggleDone(occurrenceId(done, ANCHOR));
        await moveTask(occurrenceId(someday, ANCHOR), { date: null });
        await haircut({ type: 'daily', every: 1 });

        expect(await carryOverTasks(TODAY)).toBe(0);
    });
});

describe('completing the first one early', () => {
    /** Every 2 days from 1 Jan, done on 28 Dec. */
    async function early(): Promise<{ id: string; first: string }> {
        const task = await createTask({ text: 'Water', date: '2027-01-01' });

        await setRecurrence(task.id, {
            type: 'daily',
            every: 2,
            from: 'completion',
        });

        const first = await toggleDone(occurrenceId(task.id, '2027-01-01'));

        return { id: task.id, first: first.id };
    }

    it('shows the next one before the date of the series', async () => {
        const { first } = await early();
        const item = await queryTask(first);

        // A range that ends before the series starts.
        expect(await queryRangeItems(TODAY, '2026-12-30')).toMatchObject([
            { kind: 'occurrence', date: '2026-12-30' },
        ]);
        expect(await queryNextPendingDate(item!)).toBe('2026-12-30');
    });

    it('ends for good', async () => {
        const { id, first } = await early();

        await deleteTask(occurrenceId(id, '2026-12-30'), { scope: 'future' });
        expect(await shown()).toEqual(['Water✓@2027-01-01']);

        await deleteTask(first);
        expect(await shown()).toEqual([]);
    });

    it('keeps the next date after a future edit on the first one', async () => {
        const { id, first } = await early();

        await toggleDone(occurrenceId(id, '2026-12-30'));
        // 30 Dec stands for the second one already.
        expect(await shown()).toContain('Water@2026-12-31');

        await updateTask(first, { text: 'Garden' }, { scope: 'future' });
        expect(await shown()).toContain('Garden@2026-12-31');
        expect(await shown()).toHaveLength(3);
    });
});

describe('splitting', () => {
    /** Done on 28 Dec, so the pending one is on 18 Jan. */
    async function doneOnce(): Promise<{ id: string; done: string }> {
        const id = await haircut();

        await moveTask(occurrenceId(id, ANCHOR), { date: TODAY });

        return { id, done: (await toggleDone(occurrenceId(id, ANCHOR))).id };
    }

    it('starts the new series where the pending item is shown, keeping history', async () => {
        const { id, done } = await doneOnce();

        await moveTask(occurrenceId(id, NEXT), { date: '2027-01-20' });

        const undo = createUndoLog();
        const edited = await updateTask(
            occurrenceId(id, NEXT),
            { text: 'Barber' },
            { scope: 'future', undo },
        );

        expect(edited).toMatchObject({
            kind: 'occurrence',
            date: '2027-01-20',
        });
        expect(await shown()).toEqual([
            `Haircut✓@${TODAY}`,
            'Barber@2027-01-20',
        ]);

        // History changes never bring the old series back.
        await deleteTask(done);
        expect(await shown()).toEqual(['Barber@2027-01-20']);

        await undoChanges(undo);
        expect(await shown()).toEqual(['Haircut@2027-01-20']);
    });

    it('keeps the id of a series without history', async () => {
        const id = await haircut();
        const result = await setRecurrence(occurrenceId(id, ANCHOR), {
            ...EVERY_21,
            every: 7,
        });

        expect(result.id).toBe(occurrenceId(id, ANCHOR));
        expect(await db.tasks.count()).toBe(1);
    });

    it('stays on its day when the first occurrence had been edited', async () => {
        const id = await haircut();

        await updateTask(occurrenceId(id, ANCHOR), { notes: 'Short' });
        await setRecurrence(occurrenceId(id, ANCHOR), {
            ...EVERY_21,
            every: 7,
        });

        expect(await shown()).toEqual([`Haircut@${ANCHOR}`]);
        expect((await db.tasks.get(id))?.deleted_at).not.toBeNull();
    });

    it('keeps a done item done and counts the new rule from it', async () => {
        const { done } = await doneOnce();
        const result = await setRecurrence(done, { ...EVERY_21, every: 30 });

        expect(result).toMatchObject({ id: done, done: true, date: TODAY });
        expect(await shown()).toEqual([
            `Haircut✓@${TODAY}`,
            'Haircut@2027-01-27',
        ]);
    });

    it('takes a done occurrence of a scheduled series into the new rule', async () => {
        const id = await haircut({ type: 'daily', every: 21 });
        const done = await toggleDone(occurrenceId(id, ANCHOR));

        await setRecurrence(done.id, EVERY_21);

        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            `Haircut@${NEXT}`,
        ]);
    });

    it('starts a completion rule where a moved scheduled occurrence is shown', async () => {
        const id = await haircut({ type: 'daily', every: 21 });

        await moveTask(occurrenceId(id, ANCHOR), { date: TODAY });
        await setRecurrence(occurrenceId(id, ANCHOR), EVERY_21);

        expect(await shown()).toEqual([`Haircut@${TODAY}`]);
    });

    it('brings what was skipped after a done item along', async () => {
        const { id, done } = await doneOnce();

        await deleteTask(occurrenceId(id, NEXT));
        expect(await shown()).toEqual([
            `Haircut✓@${TODAY}`,
            'Haircut@2027-02-08',
        ]);

        await updateTask(done, { text: 'Barber' }, { scope: 'future' });

        expect(await shown()).toEqual([
            `Barber✓@${TODAY}`,
            'Barber@2027-02-08',
        ]);
    });

    it('only leaves history when the series stops', async () => {
        const { id } = await doneOnce();

        await deleteTask(occurrenceId(id, NEXT), { scope: 'future' });

        expect(await shown()).toEqual([`Haircut✓@${TODAY}`]);
    });

    it('does not bring an ended series back at the first of several done early', async () => {
        const task = await createTask({ text: 'Water', date: '2027-01-10' });

        await setRecurrence(task.id, { ...EVERY_21, every: 1 });

        const first = await toggleDone(occurrenceId(task.id, '2027-01-10'));

        await toggleDone(occurrenceId(task.id, '2026-12-29'));
        await setRecurrence(first.id, null);

        expect(await shown()).toEqual([
            'Water✓@2026-12-29',
            'Water✓@2027-01-10',
        ]);
    });

    it('refuses null or another kind of rule on the row of an ended series', async () => {
        const id = await haircut({ ...EVERY_21, until: '2026-12-20' });

        await toggleDone(occurrenceId(id, ANCHOR));

        await expect(setRecurrence(id, null)).rejects.toThrow('has ended');
        await expect(
            setRecurrence(id, { type: 'daily', every: 21 }),
        ).rejects.toThrow('has ended');

        // Its own rule can still be extended.
        await setRecurrence(id, EVERY_21);
        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            `Haircut@${NEXT}`,
        ]);
    });

    it('leaves what was done as plain tasks when a scheduled series is replaced from its first date', async () => {
        const id = await haircut({ type: 'daily', every: 7 });
        const done = await toggleDone(occurrenceId(id, '2026-12-26'));

        await setRecurrence(occurrenceId(id, ANCHOR), EVERY_21);

        expect(await db.tasks.get(done.id)).toMatchObject({
            done: true,
            series_id: null,
            deleted_at: null,
        });
        expect(await shown()).toEqual([
            `Haircut@${ANCHOR}`,
            'Haircut✓@2026-12-26',
        ]);
    });

    it('raises until for an item carried past it', async () => {
        const id = await haircut({ ...EVERY_21, until: '2026-12-20' });

        await carryOverTasks(TODAY);

        const item = await updateTask(
            occurrenceId(id, ANCHOR),
            { text: 'Barber' },
            { scope: 'future' },
        );
        const series = (await db.tasks.get(
            (item as Task).series_id as string,
        )) as Task;

        expect(series).toMatchObject({
            date: TODAY,
            recurrence: { until: TODAY },
        });
    });

    it('keeps a pending item in Someday there', async () => {
        const id = await haircut();

        await moveTask(occurrenceId(id, ANCHOR), { date: null });
        await updateTask(
            occurrenceId(id, ANCHOR),
            { text: 'Barber' },
            { scope: 'future' },
        );

        expect(
            (await listTasksIn({ date: null })).map((task) => task.text),
        ).toEqual(['Barber']);
        expect(await shown()).toEqual([]);
    });

    it('leaves the next date alone when a done one leaves the series', async () => {
        const { done } = await doneOnce();

        await setRecurrence(done, null, { scope: 'this' });

        expect(await shown()).toEqual([`Haircut✓@${TODAY}`, `Haircut@${NEXT}`]);
    });

    it('applies a calendar rule on the series row to its pending item', async () => {
        const { id } = await doneOnce();

        await setRecurrence(id, { type: 'daily', every: 40 });

        expect(await shown()).toEqual([
            `Haircut✓@${TODAY}`,
            `Haircut@${NEXT}`,
            'Haircut@2027-02-27',
        ]);
    });

    it('gives one item a series of its own, done or not', async () => {
        const { id, done } = await doneOnce();
        const weekly: Recurrence = { ...EVERY_21, every: 7 };

        // Done: stays done in the new series; the old next date stays too.
        await setRecurrence(done, weekly, { scope: 'this' });
        expect(await shown()).toEqual([
            `Haircut✓@${TODAY}`,
            'Haircut@2027-01-04',
            `Haircut@${NEXT}`,
        ]);

        // Pending: the old series goes on from the date it leaves.
        await setRecurrence(occurrenceId(id, NEXT), weekly, { scope: 'this' });
        expect(await shown()).toEqual([
            `Haircut✓@${TODAY}`,
            'Haircut@2027-01-04',
            `Haircut@${NEXT}`,
            'Haircut@2027-02-08',
        ]);
    });

    it('never shows a losing duplicate after its winner moves', async () => {
        const { id, done } = await doneOnce();
        const winner = (await db.tasks.get(done)) as Task;

        await db.tasks.put({
            ...winner,
            id: 'duplicate',
            text: 'Loser',
            updated_at: '2026-12-01T00:00:00.000Z',
        });
        await toggleDone(occurrenceId(id, NEXT));
        await setRecurrence(done, { ...EVERY_21, every: 30 });

        expect((await shown()).some((item) => item.startsWith('Loser'))).toBe(
            false,
        );
    });

    it('keeps later history whose date is the new anchor', async () => {
        const id = await haircut({ ...EVERY_21, every: 1 });

        await toggleDone(occurrenceId(id, ANCHOR));

        // The next occurrence is the one of 29 Dec; the first moves there.
        const next = '2026-12-29';

        await toggleDone(occurrenceId(id, next));
        await moveTask(occurrenceId(id, ANCHOR), { date: next });
        await updateTask(
            occurrenceId(id, ANCHOR),
            { text: 'Barber' },
            { scope: 'future' },
        );

        expect((await shown()).filter((item) => item.includes('✓'))).toEqual(
            expect.arrayContaining([`Barber✓@${next}`, `Haircut✓@${next}`]),
        );
    });
});

// Same names as the server's cases (tests/Feature/Tasks/CompletionRecurrenceTest.php).
describe('a done task that is given a rule', () => {
    /** A plain task on 19 Dec, done on 28 Dec. */
    async function donePlain(): Promise<Task> {
        const task = await createTask({ text: 'Haircut', date: ANCHOR });

        return (await toggleDone(task.id)) as Task;
    }

    const EVERY_WEEK: Recurrence = { type: 'daily', every: 7 };
    const MONTHLY: Recurrence = { type: 'monthly', day: 5 };

    it('stays done and counts a completion rule from the day it was done', async () => {
        const task = await donePlain();
        const result = await setRecurrence(task.id, EVERY_21);

        expect(result).toMatchObject({
            kind: 'exception',
            seriesId: task.id,
            occurrence_date: ANCHOR,
            date: ANCHOR,
            done: true,
            done_at: task.done_at,
        });
        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            `Haircut@${NEXT}`,
        ]);
        expect(await db.tasks.count()).toBe(2);
    });

    it('counts from its own date when done_at is missing', async () => {
        const task = await donePlain();

        await db.tasks.update(task.id, { done_at: null });
        await setRecurrence(task.id, EVERY_21);

        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            'Haircut@2027-01-09',
        ]);
    });

    it('stays done in a scheduled series that turns to completion', async () => {
        const id = await haircut(EVERY_WEEK);

        await toggleDone(occurrenceId(id, ANCHOR));
        await moveTask(occurrenceId(id, '2026-12-26'), { date: TODAY });
        // A later one was changed, but not done.
        await updateTask(occurrenceId(id, '2027-01-02'), { notes: 'Short' });

        const done = (await toggleDone(occurrenceId(id, '2026-12-26'))) as Task;
        const result = await setRecurrence(done.id, EVERY_21);

        expect(result).toMatchObject({
            id: done.id,
            done: true,
            date: TODAY,
            done_at: done.done_at,
        });
        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            `Haircut✓@${TODAY}`,
            `Haircut@${NEXT}`,
        ]);
    });

    it('stays done with a rule on fixed dates', async () => {
        const task = await donePlain();
        const result = await setRecurrence(task.id, {
            ...EVERY_WEEK,
            until: '2027-01-02',
        });

        expect(result).toMatchObject({ done: true, done_at: task.done_at });
        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            'Haircut@2026-12-26',
            'Haircut@2027-01-02',
        ]);
    });

    it('keeps its day when the rule skips it', async () => {
        const task = await donePlain();

        await setRecurrence(task.id, MONTHLY);

        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            'Haircut@2027-01-05',
            'Haircut@2027-02-05',
        ]);
    });

    it('stays when its series is deleted from the first date of a rule that skips its day', async () => {
        const task = await donePlain();
        const done = await setRecurrence(task.id, MONTHLY);

        await deleteTask(occurrenceId(task.id, '2027-01-05'), {
            scope: 'future',
        });

        expect(await db.tasks.get(done.id)).toMatchObject({
            series_id: null,
            deleted_at: null,
        });
        expect(await shown()).toEqual([`Haircut✓@${ANCHOR}`]);
    });

    it('stays done when a scheduled series gets another rule on fixed dates', async () => {
        const id = await haircut(EVERY_WEEK);
        const done = await toggleDone(occurrenceId(id, ANCHOR));

        await toggleDone(occurrenceId(id, '2026-12-26'));

        const result = await setRecurrence(done.id, MONTHLY);

        expect(result).toMatchObject({ id: done.id, done: true });
        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            'Haircut✓@2026-12-26',
            'Haircut@2027-01-05',
            'Haircut@2027-02-05',
        ]);
    });

    it('stays done when only it leaves for a rule on fixed dates', async () => {
        const id = await haircut({ ...EVERY_WEEK, until: '2026-12-26' });
        const done = await toggleDone(occurrenceId(id, ANCHOR));

        await setRecurrence(done.id, MONTHLY, { scope: 'this' });

        expect(await shown()).toEqual([
            `Haircut✓@${ANCHOR}`,
            'Haircut@2026-12-26',
            'Haircut@2027-01-05',
            'Haircut@2027-02-05',
        ]);
    });

    const CHECKED = { id: 's1', text: 'Book', done: true };
    const UNCHECKED = { ...CHECKED, done: false };

    it('keeps its checked subtasks, and the next one starts with none', async () => {
        for (const rule of [EVERY_21, EVERY_WEEK]) {
            const task = await donePlain();

            await updateTask(task.id, { subtasks: [CHECKED] });

            const done = await setRecurrence(task.id, rule);

            expect(done.subtasks).toEqual([CHECKED]);
            expect((await db.tasks.get(task.id))?.subtasks).toEqual([
                UNCHECKED,
            ]);
        }
    });

    it('keeps its checked subtasks when it changes series, and the next one starts with none', async () => {
        for (const scope of ['this', 'future'] as const) {
            const id = await haircut(EVERY_WEEK);
            const done = await toggleDone(occurrenceId(id, ANCHOR));

            await updateTask(done.id, { subtasks: [CHECKED] });

            const result = (await setRecurrence(done.id, EVERY_21, {
                scope,
            })) as Task;

            expect(result.subtasks).toEqual([CHECKED]);

            // The same when its next change is for all future ones.
            const renamed = (await updateTask(
                result.id,
                { text: 'Barber' },
                { scope: 'future' },
            )) as Task;

            expect(renamed.subtasks).toEqual([CHECKED]);

            for (const { series_id } of [result, renamed]) {
                const series = await db.tasks.get(series_id as string);

                expect(series?.subtasks).toEqual([UNCHECKED]);
            }
        }
    });

    it('is as it was after undoing the rule, and can get one again', async () => {
        const task = await donePlain();
        const undo = createUndoLog();
        const before = await db.tasks.get(task.id);

        await setRecurrence(task.id, EVERY_21, { undo });
        await undoChanges(undo);

        expect(await db.tasks.get(task.id)).toEqual({
            ...before,
            updated_at: expect.any(String),
        });
        expect(await shown()).toEqual([`Haircut✓@${ANCHOR}`]);

        // What the undo leaves behind does not hide the first one.
        await toggleDone(task.id);
        await setRecurrence(task.id, EVERY_21);
        expect(await shown()).toEqual([`Haircut@${ANCHOR}`]);
    });

    it('is as it was after undoing the change of a scheduled series', async () => {
        const id = await haircut(EVERY_WEEK);
        const done = await toggleDone(occurrenceId(id, ANCHOR));
        const before = await shown();

        for (const rule of [EVERY_21, MONTHLY]) {
            const undo = createUndoLog();

            await setRecurrence(done.id, rule, { undo });
            expect(await shown()).not.toEqual(before);
            await undoChanges(undo);
            expect(await shown()).toEqual(before);
        }
    });
});

describe('deleting the series', () => {
    it('undoes a delete of a done item and all future', async () => {
        const id = await haircut();
        const first = await toggleDone(occurrenceId(id, ANCHOR));

        await updateTask(first.id, { notes: 'Short' });
        await toggleDone(occurrenceId(id, NEXT));

        const before = await shown();
        const undo = createUndoLog();

        await deleteTask(first.id, { scope: 'future', undo });
        await undoChanges(undo);

        expect(await shown()).toEqual(before);
        expect(await queryTask(occurrenceId(id, ANCHOR))).toMatchObject({
            id: first.id,
            done: true,
            notes: 'Short',
        });
    });

    it('restores it with its history and pending item', async () => {
        const id = await haircut();

        await toggleDone(occurrenceId(id, ANCHOR));
        await moveTask(occurrenceId(id, NEXT), { date: '2027-01-20' });

        const before = await shown();

        await deleteTask(id);
        expect(await shown()).toEqual([]);

        await restoreTask(id);
        expect(await shown()).toEqual(before);
    });
});
