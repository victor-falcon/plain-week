import { describe, expect, it } from 'vite-plus/test';
import type { Recurrence, Task } from '@/lib/db/types';
import { toItem } from '@/lib/recurrence/expand';
import type { SeriesItem } from '@/lib/recurrence/expand';
import { makeTask } from '@/test/fixtures';
import {
    asksScope,
    draftToRecurrence,
    nextRepeat,
    repeatDraft,
    rowKey,
    sameRecurrence,
    summarizeRecurrence,
    weekdayName,
} from './repeat';

const TODAY = new Date(2026, 9, 15);

describe('repeatDraft', () => {
    it('starts at "Never" with the anchor weekday and day of the month', () => {
        // 2026-10-14 is a Wednesday.
        expect(repeatDraft('2026-10-14', null)).toEqual({
            kind: 'never',
            every: 2,
            from: 'completion',
            weekdays: [3],
            day: 14,
            until: null,
        });
    });

    it('shows the current rule', () => {
        expect(
            repeatDraft('2026-10-14', {
                type: 'weekly',
                weekdays: [1, 3],
                until: '2026-12-31',
            }),
        ).toEqual({
            kind: 'weekly',
            every: 2,
            from: 'completion',
            weekdays: [1, 3],
            day: 14,
            until: '2026-12-31',
        });
        expect(repeatDraft('2026-10-31', { type: 'monthly', day: 31 })).toEqual(
            {
                kind: 'monthly',
                every: 2,
                from: 'completion',
                weekdays: [6],
                day: 31,
                until: null,
            },
        );
        expect(repeatDraft('2026-10-14', { type: 'daily', every: 21 })).toEqual(
            {
                kind: 'daily',
                every: 21,
                from: null,
                weekdays: [3],
                day: 14,
                until: null,
            },
        );
    });
});

describe('draftToRecurrence', () => {
    it('builds the rule with sorted weekdays and the end date', () => {
        expect(
            draftToRecurrence({
                kind: 'weekly',
                every: 2,
                from: null,
                weekdays: [5, 1, 3],
                day: 1,
                until: '2026-12-31',
            }),
        ).toEqual({ type: 'weekly', weekdays: [1, 3, 5], until: '2026-12-31' });
        expect(
            draftToRecurrence({
                kind: 'monthly',
                every: 2,
                from: null,
                weekdays: [1],
                day: 31,
                until: null,
            }),
        ).toEqual({ type: 'monthly', day: 31 });
        expect(
            draftToRecurrence({
                kind: 'never',
                every: 2,
                from: null,
                weekdays: [1],
                day: 1,
                until: null,
            }),
        ).toBeNull();
        expect(
            draftToRecurrence({
                kind: 'daily',
                every: 21,
                from: null,
                weekdays: [1],
                day: 1,
                until: '2026-12-31',
            }),
        ).toEqual({ type: 'daily', every: 21, until: '2026-12-31' });
    });

    it('keeps what a daily rule counts from, and only there', () => {
        const rule = { type: 'daily', every: 21, from: 'completion' } as const;
        const draft = repeatDraft('2026-10-14', rule);

        expect(draft.from).toBe('completion');
        expect(draftToRecurrence(draft)).toEqual(rule);
        expect(draftToRecurrence({ ...draft, kind: 'monthly' })).toEqual({
            type: 'monthly',
            day: 14,
        });
        expect(sameRecurrence(rule, { type: 'daily', every: 21 })).toBe(false);
        expect(sameRecurrence(rule, { ...rule, until: null })).toBe(true);
    });
});

describe('sameRecurrence', () => {
    it('ignores weekday order and compares the end date', () => {
        expect(
            sameRecurrence(
                { type: 'weekly', weekdays: [3, 1] },
                { type: 'weekly', weekdays: [1, 3], until: null },
            ),
        ).toBe(true);
        expect(
            sameRecurrence(
                { type: 'monthly', day: 3 },
                { type: 'monthly', day: 3, until: '2026-12-31' },
            ),
        ).toBe(false);
        expect(sameRecurrence(null, { type: 'monthly', day: 3 })).toBe(false);
        expect(sameRecurrence(null, null)).toBe(true);
        expect(
            sameRecurrence(
                { type: 'daily', every: 21 },
                { type: 'daily', every: 21, until: null },
            ),
        ).toBe(true);
        expect(
            sameRecurrence(
                { type: 'daily', every: 21 },
                { type: 'daily', every: 7 },
            ),
        ).toBe(false);
        expect(
            sameRecurrence(
                { type: 'daily', every: 1 },
                { type: 'weekly', weekdays: [1, 2, 3, 4, 5, 6, 7] },
            ),
        ).toBe(false);
    });
});

describe('summarizeRecurrence', () => {
    it('lists weekdays from Monday', () => {
        expect(
            summarizeRecurrence({ type: 'weekly', weekdays: [7, 3, 1] }, TODAY),
        ).toBe('Every Mon, Wed, Sun');
        expect(
            summarizeRecurrence(
                { type: 'weekly', weekdays: [1, 2, 3, 4, 5, 6, 7] },
                TODAY,
            ),
        ).toBe('Every day');
    });

    it('describes daily rules', () => {
        expect(summarizeRecurrence({ type: 'daily', every: 1 }, TODAY)).toBe(
            'Every day',
        );
        expect(summarizeRecurrence({ type: 'daily', every: 21 }, TODAY)).toBe(
            'Every 21 days',
        );
        expect(
            summarizeRecurrence(
                { type: 'daily', every: 21, until: '2026-12-31' },
                TODAY,
            ),
        ).toBe('Every 21 days, until 31 Dec');
    });

    it('says when a daily rule counts from completion', () => {
        const rule = { type: 'daily', from: 'completion' } as const;

        expect(summarizeRecurrence({ ...rule, every: 1 }, TODAY)).toBe(
            '1 day after done',
        );
        expect(
            summarizeRecurrence(
                { ...rule, every: 21, until: '2026-12-31' },
                TODAY,
            ),
        ).toBe('21 days after done, until 31 Dec');
    });

    it('describes monthly rules and the end date', () => {
        expect(summarizeRecurrence({ type: 'monthly', day: 31 }, TODAY)).toBe(
            'Monthly on day 31',
        );
        expect(
            summarizeRecurrence(
                { type: 'monthly', day: 1, until: '2026-12-31' },
                TODAY,
            ),
        ).toBe('Monthly on day 1, until 31 Dec');
    });
});

describe('weekdayName', () => {
    it('names ISO weekdays', () => {
        expect(weekdayName(1)).toBe('Mon');
        expect(weekdayName(7, 'long')).toBe('Sunday');
    });
});

describe('asksScope and rowKey', () => {
    const base = { ...makeTask(), seriesId: 's', occurrenceDate: '2026-10-14' };

    it('asks for occurrences and for exceptions of a live series', () => {
        expect(asksScope({ ...base, kind: 'occurrence' }, undefined)).toBe(
            true,
        );
        expect(asksScope({ ...base, kind: 'exception' }, null)).toBe(false);
        expect(asksScope({ ...makeTask(), kind: 'task' }, null)).toBe(false);
    });

    it('keys an occurrence and its exception alike', () => {
        expect(
            rowKey({ ...base, id: 's:2026-10-14', kind: 'occurrence' }),
        ).toBe(rowKey({ ...base, id: 'row', kind: 'exception' }));
        expect(rowKey({ ...makeTask(), id: 'plain', kind: 'task' })).toBe(
            'plain',
        );
    });
});

describe('nextRepeat', () => {
    const NOW = '2026-12-28';
    const daily = (
        every: number,
        more: { from?: 'completion'; until?: string } = {},
    ): Extract<Recurrence, { type: 'daily' }> => ({
        type: 'daily',
        every,
        ...more,
    });
    const completion = daily(21, { from: 'completion' });
    const plain = (date: string, more: Partial<Task> = {}) =>
        toItem(makeTask({ date, ...more }));
    const series = (date: string, recurrence: Recurrence) =>
        toItem(makeTask({ id: 's', date, recurrence })) as SeriesItem;
    const exception = (occurrence_date: string, more: Partial<Task> = {}) =>
        makeTask({
            series_id: 's',
            occurrence_date,
            date: occurrence_date,
            ...more,
        });

    it('counts from today for a task done today', () => {
        expect(
            nextRepeat(plain('2026-12-19'), null, [], completion, NOW),
        ).toEqual({ doneOn: NOW, date: '2027-01-18' });
    });

    it('counts from the scheduled date otherwise', () => {
        expect(
            nextRepeat(plain('2026-12-19'), null, [], daily(21), NOW),
        ).toEqual({ doneOn: null, date: '2027-01-09' });
        // An overdue task of every day is back today already.
        expect(
            nextRepeat(plain('2026-12-26'), null, [], daily(1), NOW)?.date,
        ).toBe(NOW);
    });

    it('takes a task in the future as done on its date', () => {
        expect(
            nextRepeat(plain('2027-01-10'), null, [], completion, NOW),
        ).toEqual({ doneOn: '2027-01-10', date: '2027-01-31' });
        expect(
            nextRepeat(plain('2027-01-10'), null, [], daily(21), NOW)?.date,
        ).toBe('2027-01-31');
    });

    it('has no next date when the rule ends before it', () => {
        const until = '2027-01-05';

        expect(
            nextRepeat(
                plain('2026-12-19'),
                null,
                [],
                daily(21, { from: 'completion', until }),
                NOW,
            )?.date,
        ).toBeNull();
        expect(
            nextRepeat(plain('2026-12-19'), null, [], daily(21, { until }), NOW)
                ?.date,
        ).toBeNull();
    });

    it('uses the date where a moved occurrence is shown', () => {
        const fixed = series('2026-12-01', daily(7));
        const moved = exception('2026-12-29', { date: '2026-12-31' });

        expect(
            nextRepeat(toItem(moved), fixed, [moved], completion, NOW),
        ).toEqual({ doneOn: '2026-12-31', date: '2027-01-21' });
    });

    it('uses the history of a rule that stays as it is', () => {
        const skipped = exception('2027-01-04', {
            deleted_at: '2026-12-28T10:00:00.000Z',
        });
        const first = exception('2026-12-28');

        expect(
            nextRepeat(
                toItem(first),
                series('2026-12-28', daily(7)),
                [first, skipped],
                daily(7),
                NOW,
            )?.date,
        ).toBe('2027-01-11');
    });

    it('counts a done task from the day it was done', () => {
        const done = exception('2026-12-19', {
            done: true,
            done_at: new Date('2026-12-20T12:00:00').toISOString(),
        });

        expect(
            nextRepeat(
                toItem(done),
                series('2026-12-19', completion),
                [done],
                completion,
                NOW,
            ),
        ).toEqual({ doneOn: null, date: '2027-01-10' });
    });

    it('counts a done task without a series from the day it was done', () => {
        const done = plain('2026-12-19', {
            done: true,
            done_at: new Date('2026-12-20T12:00:00').toISOString(),
        });

        expect(nextRepeat(done, null, [], completion, NOW)).toEqual({
            doneOn: null,
            date: '2027-01-10',
        });
        // On fixed dates, the first one to do can be in the past.
        expect(nextRepeat(done, null, [], daily(7), NOW)).toEqual({
            doneOn: null,
            date: '2026-12-26',
        });
    });

    it('gives no date when the next one is in Someday or depends on the scope', () => {
        const done = exception('2026-12-07', {
            done: true,
            done_at: new Date('2026-12-07T12:00:00').toISOString(),
        });
        const someday = exception('2026-12-28', {
            date: null,
            someday_column: 0,
        });
        const kept = series('2026-12-07', completion);

        expect(
            nextRepeat(toItem(done), kept, [done, someday], completion, NOW),
        ).toBeNull();
        expect(
            nextRepeat(
                toItem(done),
                kept,
                [done, someday],
                daily(10, { from: 'completion' }),
                NOW,
            ),
        ).toBeNull();
    });
});
