import { describe, expect, it } from 'vitest';
import type { FreeSummary, OutboxEntry, Task } from '@/lib/db/types';
import {
    countsAsNew,
    isWeekOver,
    latestSummary,
    monthlySavingPercent,
    remainingNewTasks,
    usedNewTasks,
} from './free-tier';

const ACCOUNT_CREATED = '2026-11-30T10:00:00.000Z';
const NOW = new Date('2026-12-02T12:00:00.000Z');

function summary(overrides: Partial<FreeSummary> = {}): FreeSummary {
    return {
        weeklyLimit: 5,
        createdThisWeek: 2,
        resetsAt: '2026-12-07T00:00:00Z',
        ...overrides,
    };
}

function task(overrides: Partial<Task> = {}): Task {
    return {
        id: 'task-1',
        text: 'Buy tickets',
        date: '2026-12-02',
        someday_column: null,
        position: 'a0',
        done: false,
        done_at: null,
        color: 'none',
        time: null,
        notes: '',
        subtasks: [],
        created_at: '2026-12-01T09:00:00.000Z',
        updated_at: '2026-12-01T09:00:00.000Z',
        deleted_at: null,
        recurrence: null,
        series_id: null,
        occurrence_date: null,
        ...overrides,
    };
}

const NEW: OutboxEntry = { task_id: 'task-1', revision: 1, new_record: true };
const EDIT: OutboxEntry = { task_id: 'task-1', revision: 2 };

describe('latestSummary', () => {
    it('picks the summary of the latest week', () => {
        const old = summary({
            resetsAt: '2026-11-30T00:00:00Z',
            createdThisWeek: 5,
        });
        const current = summary({ createdThisWeek: 1 });

        expect(latestSummary(old, current)).toBe(current);
        expect(latestSummary(current, old)).toBe(current);
    });

    it('takes the higher count within the same week', () => {
        const before = summary({ createdThisWeek: 2 });
        const after = summary({ createdThisWeek: 4 });

        expect(latestSummary(before, after)).toBe(after);
        expect(latestSummary(after, before)).toBe(after);
    });

    it('skips missing summaries', () => {
        expect(latestSummary(null, undefined)).toBeNull();
        expect(latestSummary(null, summary())).toEqual(summary());
    });
});

describe('isWeekOver', () => {
    it('is over once resetsAt has passed', () => {
        expect(isWeekOver(summary(), NOW)).toBe(false);
        expect(isWeekOver(summary(), new Date('2026-12-07T00:00:00Z'))).toBe(
            true,
        );
    });
});

describe('countsAsNew', () => {
    const none = new Set<string>();

    it('counts a live row made here after the account existed', () => {
        expect(countsAsNew(task(), NEW, ACCOUNT_CREATED, none)).toBe(true);
    });

    it('never counts edits of rows the server has', () => {
        expect(countsAsNew(task(), EDIT, ACCOUNT_CREATED, none)).toBe(false);
        expect(countsAsNew(task(), undefined, ACCOUNT_CREATED, none)).toBe(
            false,
        );
    });

    it('never counts a guest or demo task made before signing up', () => {
        const guest = task({ created_at: '2026-11-30T09:59:59.999Z' });

        expect(countsAsNew(guest, NEW, ACCOUNT_CREATED, none)).toBe(false);
    });

    it('never counts a deleted row', () => {
        const deleted = task({ deleted_at: '2026-12-01T10:00:00.000Z' });

        expect(countsAsNew(deleted, NEW, ACCOUNT_CREATED, none)).toBe(false);
    });

    it('counts a new series as one task', () => {
        const series = task({
            recurrence: { type: 'weekly', weekdays: [1] },
        });

        expect(countsAsNew(series, NEW, ACCOUNT_CREATED, none)).toBe(true);
    });

    it('never counts an exception of a local series, but counts an orphan', () => {
        const exception = task({
            series_id: 'series-1',
            occurrence_date: '2026-12-07',
        });

        expect(
            countsAsNew(exception, NEW, ACCOUNT_CREATED, new Set(['series-1'])),
        ).toBe(false);
        expect(countsAsNew(exception, NEW, ACCOUNT_CREATED, none)).toBe(true);
    });
});

describe('remainingNewTasks', () => {
    it('subtracts the server count and the rows not pushed yet', () => {
        expect(remainingNewTasks(summary({ createdThisWeek: 2 }), 1, NOW)).toBe(
            2,
        );
    });

    it('never goes below zero', () => {
        expect(remainingNewTasks(summary({ createdThisWeek: 5 }), 3, NOW)).toBe(
            0,
        );
    });

    it('starts over once the summary week is over', () => {
        const lastWeek = summary({
            createdThisWeek: 5,
            resetsAt: '2026-11-30T00:00:00Z',
        });

        expect(remainingNewTasks(lastWeek, 1, NOW)).toBe(4);
    });

    it('reports what was used, capped at the limit', () => {
        expect(usedNewTasks(summary({ createdThisWeek: 2 }), 1, NOW)).toBe(3);
        expect(usedNewTasks(summary({ createdThisWeek: 5 }), 4, NOW)).toBe(5);
    });
});

describe('monthlySavingPercent', () => {
    it('compares Monthly with a month of Weekly', () => {
        expect(monthlySavingPercent('2,99 €', '7,99 €')).toBe(38);
        expect(monthlySavingPercent('$2.99', '$7.99')).toBe(38);
    });

    it('is null without a saving or a readable price', () => {
        expect(monthlySavingPercent('1,00 €', '9,99 €')).toBeNull();
        expect(monthlySavingPercent('', '7,99 €')).toBeNull();
    });
});
