import { describe, expect, it } from 'vite-plus/test';
import type { Recurrence, Task } from '@/lib/db/types';
import { makeTask } from '@/test/fixtures';
import { addDays, daysBetween, daysInMonth, isoWeekday } from './dates';
import {
    completionPending,
    expandSeries,
    firstRuleDate,
    isRecurring,
    matchesRule,
    normalizeRecurrence,
    occurrenceId,
    parseOccurrenceId,
    startsSeries,
    toItem,
    winningException,
} from './expand';
import type { SeriesItem } from './expand';

function series(
    recurrence: Recurrence,
    overrides: Partial<Task> = {},
): SeriesItem {
    const item = toItem(
        makeTask({
            id: 'series',
            text: 'Gym',
            date: '2026-10-12',
            recurrence,
            ...overrides,
        }),
    );

    if (item.kind !== 'series') {
        throw new Error('Not a series.');
    }

    return item;
}

function exception(occurrenceDate: string, overrides: Partial<Task> = {}) {
    return makeTask({
        id: `exception-${occurrenceDate}`,
        date: occurrenceDate,
        series_id: 'series',
        occurrence_date: occurrenceDate,
        ...overrides,
    });
}

function dates(items: Array<{ date: string | null }>) {
    return items
        .map((item) => item.date ?? '')
        .sort((a, b) => a.localeCompare(b));
}

const WEEKDAYS: Recurrence = { type: 'weekly', weekdays: [1, 3, 5] };

describe('dates', () => {
    it('adds days across months, years and DST changes', () => {
        expect(addDays('2026-10-31', 1)).toBe('2026-11-01');
        expect(addDays('2026-12-31', 1)).toBe('2027-01-01');
        expect(addDays('2026-03-01', -1)).toBe('2026-02-28');
        expect(addDays('2028-03-01', -1)).toBe('2028-02-29');
        // Europe and the US change clocks on these dates.
        expect(addDays('2026-03-28', 2)).toBe('2026-03-30');
        expect(addDays('2026-10-24', 2)).toBe('2026-10-26');
        expect(addDays('2026-11-01', 1)).toBe('2026-11-02');
    });

    it('gives ISO weekdays', () => {
        expect(isoWeekday('2026-10-12')).toBe(1);
        expect(isoWeekday('2026-10-17')).toBe(6);
        expect(isoWeekday('2026-10-18')).toBe(7);
    });

    it('counts the days of a month, leap years included', () => {
        expect(daysInMonth('2026-02-10')).toBe(28);
        expect(daysInMonth('2028-02-10')).toBe(29);
        expect(daysInMonth('2100-02-10')).toBe(28);
        expect(daysInMonth('2000-02-10')).toBe(29);
        expect(daysInMonth('2026-04-01')).toBe(30);
        expect(daysInMonth('2026-12-01')).toBe(31);
    });
});

describe('occurrence ids', () => {
    it('round-trips', () => {
        const id = occurrenceId(
            '0190a3c4-1234-7abc-8def-0123456789ab',
            '2026-10-12',
        );

        expect(parseOccurrenceId(id)).toEqual({
            seriesId: '0190a3c4-1234-7abc-8def-0123456789ab',
            date: '2026-10-12',
        });
        expect(
            parseOccurrenceId('0190a3c4-1234-7abc-8def-0123456789ab'),
        ).toBeNull();
    });
});

describe('matchesRule', () => {
    it('counts a daily rule from its anchor, never before it', () => {
        const every21: Recurrence = { type: 'daily', every: 21 };

        expect(matchesRule(every21, '2026-10-12', '2026-10-12')).toBe(true);
        expect(matchesRule(every21, '2026-10-12', '2026-11-02')).toBe(true);
        expect(matchesRule(every21, '2026-10-12', '2026-11-23')).toBe(true);
        expect(matchesRule(every21, '2026-10-12', '2026-11-01')).toBe(false);
        expect(matchesRule(every21, '2026-10-12', '2026-09-21')).toBe(false);
        expect(
            matchesRule(
                { type: 'daily', every: 1 },
                '2026-10-12',
                '2026-10-13',
            ),
        ).toBe(true);
    });

    it('clamps a monthly day to the last day of shorter months', () => {
        const on31: Recurrence = { type: 'monthly', day: 31 };

        expect(matchesRule(on31, '2026-01-01', '2026-01-31')).toBe(true);
        expect(matchesRule(on31, '2026-01-01', '2026-02-28')).toBe(true);
        expect(matchesRule(on31, '2026-01-01', '2026-02-27')).toBe(false);
        expect(matchesRule(on31, '2026-01-01', '2026-04-30')).toBe(true);
        expect(matchesRule(on31, '2026-01-01', '2028-02-28')).toBe(false);
        expect(matchesRule(on31, '2026-01-01', '2028-02-29')).toBe(true);
        expect(
            matchesRule(
                { type: 'monthly', day: 29 },
                '2026-01-01',
                '2026-02-28',
            ),
        ).toBe(true);
        expect(
            matchesRule(
                { type: 'monthly', day: 29 },
                '2026-01-01',
                '2028-02-28',
            ),
        ).toBe(false);
        expect(
            matchesRule(
                { type: 'monthly', day: 30 },
                '2026-01-01',
                '2026-03-30',
            ),
        ).toBe(true);
        expect(
            matchesRule(
                { type: 'monthly', day: 30 },
                '2026-01-01',
                '2026-03-31',
            ),
        ).toBe(false);
    });
});

describe('expandSeries', () => {
    it('generates weekly occurrences on several weekdays', () => {
        const items = expandSeries(
            series(WEEKDAYS),
            [],
            '2026-10-12',
            '2026-10-25',
        );

        expect(dates(items)).toEqual([
            '2026-10-12',
            '2026-10-14',
            '2026-10-16',
            '2026-10-19',
            '2026-10-21',
            '2026-10-23',
        ]);
        expect(items[0]).toMatchObject({
            kind: 'occurrence',
            id: 'series:2026-10-12',
            seriesId: 'series',
            occurrenceDate: '2026-10-12',
            series_id: 'series',
            occurrence_date: '2026-10-12',
            recurrence: null,
            text: 'Gym',
            done: false,
        });
    });

    it('handles Sunday and a range across a year boundary', () => {
        const items = expandSeries(
            series({ type: 'weekly', weekdays: [7] }, { date: '2026-12-01' }),
            [],
            '2026-12-28',
            '2027-01-10',
        );

        expect(dates(items)).toEqual(['2027-01-03', '2027-01-10']);
    });

    it('starts at the series date, not before', () => {
        const items = expandSeries(
            series(WEEKDAYS, { date: '2026-10-14' }),
            [],
            '2026-10-12',
            '2026-10-18',
        );

        expect(dates(items)).toEqual(['2026-10-14', '2026-10-16']);
    });

    it('starts on the series date even when it does not match', () => {
        const items = expandSeries(
            series(WEEKDAYS, { date: '2026-10-13' }),
            [],
            '2026-10-12',
            '2026-10-18',
        );

        expect(dates(items)).toEqual(['2026-10-14', '2026-10-16']);
    });

    it('stops at until, inclusive', () => {
        const items = expandSeries(
            series({ ...WEEKDAYS, until: '2026-10-16' }),
            [],
            '2026-10-12',
            '2026-10-25',
        );

        expect(dates(items)).toEqual([
            '2026-10-12',
            '2026-10-14',
            '2026-10-16',
        ]);
        expect(
            expandSeries(
                series({ ...WEEKDAYS, until: '2026-10-11' }),
                [],
                '2026-10-12',
                '2026-10-18',
            ),
        ).toEqual([]);
    });

    it('generates monthly occurrences with the last-day clamp', () => {
        const items = expandSeries(
            series({ type: 'monthly', day: 31 }, { date: '2026-01-31' }),
            [],
            '2026-01-01',
            '2026-06-30',
        );

        expect(dates(items)).toEqual([
            '2026-01-31',
            '2026-02-28',
            '2026-03-31',
            '2026-04-30',
            '2026-05-31',
            '2026-06-30',
        ]);
    });

    it('generates daily occurrences every N days from the anchor', () => {
        const every21 = series({ type: 'daily', every: 21 });

        expect(
            dates(expandSeries(every21, [], '2026-10-01', '2027-01-31')),
        ).toEqual([
            '2026-10-12',
            '2026-11-02',
            '2026-11-23',
            '2026-12-14',
            '2027-01-04',
            '2027-01-25',
        ]);
        // A week in the middle of the gap shows nothing.
        expect(expandSeries(every21, [], '2026-10-19', '2026-10-25')).toEqual(
            [],
        );
        expect(
            dates(
                expandSeries(
                    series({ type: 'daily', every: 2, until: '2026-10-17' }),
                    [],
                    '2026-10-12',
                    '2026-10-18',
                ),
            ),
        ).toEqual(['2026-10-12', '2026-10-14', '2026-10-16']);
    });

    it('keeps the daily cadence across DST changes and leap days', () => {
        const items = expandSeries(
            series({ type: 'daily', every: 7 }, { date: '2028-02-22' }),
            [],
            '2028-02-01',
            '2028-04-10',
        );

        expect(dates(items)).toEqual([
            '2028-02-22',
            '2028-02-29',
            '2028-03-07',
            '2028-03-14',
            '2028-03-21',
            '2028-03-28',
            '2028-04-04',
        ]);
        expect(daysBetween('2026-03-28', '2026-03-30')).toBe(2);
        expect(daysBetween('2026-10-30', '2026-10-24')).toBe(-6);
    });

    it('lets an exception replace a daily occurrence', () => {
        const items = expandSeries(
            series({ type: 'daily', every: 21 }),
            [exception('2026-11-02', { date: '2026-11-04' })],
            '2026-11-02',
            '2026-11-08',
        );

        expect(items.map((item) => [item.kind, item.date])).toEqual([
            ['exception', '2026-11-04'],
        ]);
    });

    it('lands on 29 February in a leap year', () => {
        const items = expandSeries(
            series({ type: 'monthly', day: 30 }, { date: '2028-01-01' }),
            [],
            '2028-02-01',
            '2028-03-31',
        );

        expect(dates(items)).toEqual(['2028-02-29', '2028-03-30']);
    });

    it('lets an exception replace its occurrence, wherever it moved', () => {
        const moved = exception('2026-10-14', {
            date: '2026-10-15',
            text: 'Gym (moved)',
        });
        const elsewhere = exception('2026-10-16', { date: '2026-11-02' });
        const items = expandSeries(
            series(WEEKDAYS),
            [moved, elsewhere],
            '2026-10-12',
            '2026-10-18',
        );

        expect(items.map((item) => [item.kind, item.date])).toEqual([
            ['occurrence', '2026-10-12'],
            ['exception', '2026-10-15'],
        ]);
        expect(items[1]).toMatchObject({
            id: moved.id,
            seriesId: 'series',
            occurrenceDate: '2026-10-14',
            text: 'Gym (moved)',
        });
    });

    it('hides the occurrence of a deleted exception', () => {
        const items = expandSeries(
            series(WEEKDAYS),
            [exception('2026-10-14', { deleted_at: '2026-10-13T00:00:00Z' })],
            '2026-10-12',
            '2026-10-18',
        );

        expect(dates(items)).toEqual(['2026-10-12', '2026-10-16']);
    });

    it('ignores exceptions of other series and deleted series', () => {
        const other = exception('2026-10-14', { series_id: 'other' });

        expect(
            dates(
                expandSeries(
                    series(WEEKDAYS),
                    [other],
                    '2026-10-12',
                    '2026-10-18',
                ),
            ),
        ).toEqual(['2026-10-12', '2026-10-14', '2026-10-16']);
        expect(
            expandSeries(
                series(WEEKDAYS, { deleted_at: '2026-10-13T00:00:00Z' }),
                [],
                '2026-10-12',
                '2026-10-18',
            ),
        ).toEqual([]);
    });
});

describe('duplicate exceptions', () => {
    const older = exception('2026-10-14', {
        id: 'a',
        text: 'older',
        updated_at: '2026-10-13T10:00:00.000Z',
    });
    const newer = exception('2026-10-14', {
        id: 'b',
        text: 'newer',
        date: '2026-10-15',
        updated_at: '2026-10-13T11:00:00.000Z',
    });

    it('shows only the newest one', () => {
        const items = expandSeries(
            series(WEEKDAYS),
            [newer, older],
            '2026-10-12',
            '2026-10-18',
        );

        expect(items.map((item) => item.text)).toEqual(['Gym', 'Gym', 'newer']);
        expect(winningException([older, newer])?.id).toBe('b');
    });

    it('breaks a timestamp tie by id', () => {
        const tie = { ...newer, updated_at: older.updated_at };

        expect(winningException([tie, older])?.id).toBe('b');
        expect(winningException([older, tie])?.id).toBe('b');
    });

    it('hides the occurrence when the winner is deleted', () => {
        const deleted = {
            ...newer,
            deleted_at: '2026-10-13T11:00:00.000Z',
        };

        expect(
            dates(
                expandSeries(
                    series(WEEKDAYS),
                    [older, deleted],
                    '2026-10-12',
                    '2026-10-18',
                ),
            ),
        ).toEqual(['2026-10-12', '2026-10-16']);
    });
});

describe('normalizeRecurrence', () => {
    it('sorts and dedupes weekdays and drops an empty until', () => {
        expect(
            normalizeRecurrence(
                { type: 'weekly', weekdays: [5, 1, 5, 3], until: null },
                '2026-10-12',
            ),
        ).toEqual({ type: 'weekly', weekdays: [1, 3, 5] });
        expect(
            normalizeRecurrence(
                { type: 'monthly', day: 31, until: '2026-12-31' },
                '2026-10-12',
            ),
        ).toEqual({ type: 'monthly', day: 31, until: '2026-12-31' });
        expect(
            normalizeRecurrence(
                { type: 'daily', every: 21, until: null },
                '2026-10-12',
            ),
        ).toEqual({ type: 'daily', every: 21 });
    });

    it('refuses rules the server would refuse', () => {
        const anchor = '2026-10-12';

        expect(() =>
            normalizeRecurrence({ type: 'weekly', weekdays: [] }, anchor),
        ).toThrow();
        expect(() =>
            normalizeRecurrence(
                { type: 'weekly', weekdays: [8 as never] },
                anchor,
            ),
        ).toThrow();
        expect(() =>
            normalizeRecurrence({ type: 'monthly', day: 0 }, anchor),
        ).toThrow();
        expect(() =>
            normalizeRecurrence({ type: 'daily', every: 0 }, anchor),
        ).toThrow();
        expect(() =>
            normalizeRecurrence({ type: 'daily', every: 366 }, anchor),
        ).toThrow();
        expect(() =>
            normalizeRecurrence({ type: 'daily', every: 1.5 }, anchor),
        ).toThrow();
        expect(() =>
            normalizeRecurrence({ type: 'monthly', day: 32 }, anchor),
        ).toThrow();
        expect(() =>
            normalizeRecurrence(
                { type: 'monthly', day: 1, until: '2026-10-11' },
                anchor,
            ),
        ).toThrow();
    });
});

describe('firstRuleDate', () => {
    it('is the anchor when the rule matches it, else the next match', () => {
        expect(firstRuleDate({ type: 'monthly', day: 31 }, '2026-10-31')).toBe(
            '2026-10-31',
        );
        expect(firstRuleDate({ type: 'monthly', day: 1 }, '2026-10-31')).toBe(
            '2026-11-01',
        );
        expect(firstRuleDate({ type: 'monthly', day: 31 }, '2027-02-01')).toBe(
            '2027-02-28',
        );
        expect(firstRuleDate({ type: 'daily', every: 365 }, '2026-10-15')).toBe(
            '2026-10-15',
        );
        expect(
            firstRuleDate(
                { type: 'monthly', day: 1, until: '2026-10-31' },
                '2026-10-15',
            ),
        ).toBeNull();
    });
});

describe('startsSeries', () => {
    it('is true up to the first occurrence, even when the anchor skips it', () => {
        const monday = series(
            { type: 'weekly', weekdays: [1] },
            { date: '2026-10-12' },
        );
        const wednesday = series(
            { type: 'weekly', weekdays: [3] },
            { date: '2026-10-12' },
        );

        expect(startsSeries(monday, '2026-10-12')).toBe(true);
        expect(startsSeries(monday, '2026-10-19')).toBe(false);
        expect(startsSeries(wednesday, '2026-10-14')).toBe(true);
        expect(startsSeries(wednesday, '2026-10-21')).toBe(false);
    });
});

describe('view model', () => {
    it('tells the kinds of rows apart', () => {
        expect(toItem(makeTask()).kind).toBe('task');
        expect(toItem(exception('2026-10-12')).kind).toBe('exception');
        expect(series(WEEKDAYS).kind).toBe('series');
        expect(isRecurring(toItem(makeTask()))).toBe(false);
        expect(isRecurring(toItem(exception('2026-10-12')))).toBe(true);
    });
});

describe('counting from completion', () => {
    const ANCHOR = '2026-12-19';
    const TODAY = '2026-12-28';

    const haircut = (every = 21, until?: string) =>
        series(
            {
                type: 'daily',
                every,
                from: 'completion',
                ...(until && { until }),
            },
            { date: ANCHOR },
        );
    /** An exception done at local noon of `day`. */
    const done = (occurrenceDate: string, day: string, more = {}) =>
        exception(occurrenceDate, {
            date: day,
            done: true,
            done_at: new Date(`${day}T12:00:00`).toISOString(),
            ...more,
        });
    const skipped = (occurrenceDate: string) =>
        exception(occurrenceDate, { deleted_at: '2026-12-28T10:00:00.000Z' });
    const pending = (item: SeriesItem, rows: Task[] = []) =>
        completionPending(item, rows)?.date;
    const ghosts = (item: SeriesItem, rows: Task[], from: string, to: string) =>
        dates(
            expandSeries(item, rows, from, to, { projectFrom: TODAY }).filter(
                (shown) => shown.kind === 'occurrence' && shown.projected,
            ),
        );

    it('scheduled series unchanged', () => {
        const scheduled = series(
            { type: 'daily', every: 21 },
            { date: ANCHOR },
        );
        const rows = [done(ANCHOR, TODAY)];

        expect(
            dates(
                expandSeries(scheduled, rows, '2026-12-01', '2027-02-01', {
                    projectFrom: TODAY,
                }),
            ),
        ).toEqual([TODAY, '2027-01-09', '2027-01-30']);
    });

    it('first pending = series.date', () => {
        expect(completionPending(haircut(), [])).toMatchObject({
            kind: 'occurrence',
            id: `series:${ANCHOR}`,
            date: ANCHOR,
        });
        // Only the pending one is generated by default.
        expect(
            dates(expandSeries(haircut(), [], '2026-12-01', '2027-06-01')),
        ).toEqual([ANCHOR]);
    });

    it('completed late -> done day + N', () => {
        expect(pending(haircut(), [done(ANCHOR, TODAY)])).toBe('2027-01-18');
    });

    it('completed early -> done day + N', () => {
        const rows = [
            done(ANCHOR, ANCHOR),
            done('2027-01-09', '2027-01-02', { id: 'second' }),
        ];

        expect(pending(haircut(), rows)).toBe('2027-01-23');
    });

    it('first one completed early -> done day + N, before series.date', () => {
        const early = { ...haircut(2), date: '2027-01-01' };

        expect(pending(early, [done('2027-01-01', TODAY)])).toBe('2026-12-30');
    });

    it('next date already used -> one day later', () => {
        const early = { ...haircut(), date: '2027-01-18' };

        expect(pending(early, [done('2027-01-18', TODAY)])).toBe('2027-01-19');
    });

    it('until = series.date -> nothing after the first one', () => {
        const once = { ...haircut(2, '2027-01-01'), date: '2027-01-01' };

        expect(pending(once)).toBe('2027-01-01');
        expect(pending(once, [done('2027-01-01', TODAY)])).toBeUndefined();
    });

    it('completed twice in one day with N=1', () => {
        const rows = [
            done(ANCHOR, ANCHOR),
            done('2026-12-20', ANCHOR, { id: 'second' }),
        ];

        expect(pending(haircut(1), rows)).toBe('2026-12-21');
    });

    it('un-complete', () => {
        const row = done(ANCHOR, TODAY, { done: false, done_at: null });

        expect(completionPending(haircut(), [row])).toMatchObject({
            kind: 'exception',
            id: row.id,
            date: TODAY,
        });
    });

    it('skipped (deleted) occurrence', () => {
        expect(pending(haircut(), [skipped(ANCHOR)])).toBe('2027-01-09');
    });

    it('done, then deleted: still counts from the done day', () => {
        const row = done(ANCHOR, TODAY, {
            deleted_at: '2026-12-29T10:00:00.000Z',
        });

        expect(pending(haircut(), [row])).toBe('2027-01-18');
    });

    it('done without a readable done_at: counts from its own date', () => {
        const row = done(ANCHOR, TODAY, { done_at: null });

        expect(pending(haircut(), [row])).toBe('2027-01-09');
    });

    it('moved pending', () => {
        const rows = [exception(ANCHOR, { date: '2027-01-04' })];

        expect(pending(haircut(), rows)).toBe('2027-01-04');
        expect(ghosts(haircut(), rows, '2027-01-01', '2027-02-20')).toEqual([
            '2027-01-25',
            '2027-02-15',
        ]);
    });

    it('pending in Someday', () => {
        const rows = [exception(ANCHOR, { date: null, someday_column: 0 })];

        expect(completionPending(haircut(), rows)?.date).toBeNull();
        expect(
            expandSeries(haircut(), rows, '2026-12-01', '2027-06-01', {
                projectFrom: TODAY,
            }),
        ).toEqual([]);
    });

    it('several undone exceptions', () => {
        const rows = [
            exception('2027-01-30', { date: '2026-12-20' }),
            exception('2027-01-09', { date: '2027-01-10' }),
        ];

        expect(pending(haircut(), rows)).toBe('2027-01-10');
        expect(
            dates(expandSeries(haircut(), rows, '2026-12-01', '2027-03-01')),
        ).toEqual(['2026-12-20', '2027-01-10']);
    });

    it('until before next', () => {
        const rows = [done(ANCHOR, TODAY)];

        expect(pending(haircut(21, '2027-01-17'), rows)).toBeUndefined();
        expect(pending(haircut(21, '2027-01-18'), rows)).toBe('2027-01-18');
        expect(
            ghosts(haircut(21, '2027-02-08'), rows, '2027-01-01', '2027-06-01'),
        ).toEqual(['2027-02-08']);
    });

    it('overdue pending with ghosts from today + N', () => {
        expect(ghosts(haircut(), [], '2026-12-01', '2027-02-10')).toEqual([
            '2027-01-18',
            '2027-02-08',
        ]);
        expect(ghosts(haircut(), [], '2027-02-01', '2027-02-10')).toEqual([
            '2027-02-08',
        ]);
    });

    it('N=1 and N=21 ghosts', () => {
        const rows = [done(ANCHOR, TODAY)];

        expect(ghosts(haircut(1), rows, TODAY, '2027-01-01')).toEqual([
            '2026-12-30',
            '2026-12-31',
            '2027-01-01',
        ]);
        expect(ghosts(haircut(), rows, TODAY, '2027-03-01')).toEqual([
            '2027-02-08',
            '2027-03-01',
        ]);
    });

    it('duplicate exceptions', () => {
        const rows = [
            done(ANCHOR, '2026-12-20', { id: 'older' }),
            done(ANCHOR, TODAY, {
                id: 'newer',
                updated_at: '2026-12-28T12:00:00.000Z',
            }),
        ];

        expect(pending(haircut(), rows)).toBe('2027-01-18');
    });

    it('done_at near midnight in a non-UTC zone', () => {
        const zone = process.env.TZ;

        try {
            process.env.TZ = 'Europe/Madrid';
            // 00:30 on the 29th in Madrid.
            const row = done(ANCHOR, TODAY, {
                done_at: '2026-12-28T23:30:00.000Z',
            });

            expect(pending(haircut(), [row])).toBe('2027-01-19');
            process.env.TZ = 'America/New_York';
            expect(pending(haircut(), [row])).toBe('2027-01-18');
        } finally {
            if (zone === undefined) {
                delete process.env.TZ;
            } else {
                process.env.TZ = zone;
            }
        }
    });

    it('normalizes and validates `from`', () => {
        const rule = { type: 'daily', every: 21, from: 'completion' } as const;

        expect(normalizeRecurrence(rule, ANCHOR)).toEqual(rule);
        expect(() =>
            normalizeRecurrence(
                { ...rule, from: 'schedule' } as unknown as Recurrence,
                ANCHOR,
            ),
        ).toThrow();
    });
});
