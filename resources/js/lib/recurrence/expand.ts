import { compareTimestamps, toDateKey } from '@/lib/db/dates';
import { MAX_EVERY_DAYS } from '@/lib/db/types';
import type { Recurrence, Task } from '@/lib/db/types';
import {
    addDays,
    dayOfMonth,
    daysBetween,
    daysInMonth,
    isoWeekday,
    maxDateKey,
    minDateKey,
} from './dates';

/**
 * Recurring tasks, as pure functions over rows (see docs/architecture.md):
 * a series row holds the rule, the client generates its occurrences for the
 * dates on screen, and exception rows override single occurrences.
 */

/** A plain task row. */
export type PlainItem = Task & { kind: 'task' };

/** A series row. It is never rendered: its occurrences are. */
export type SeriesItem = Task & {
    kind: 'series';
    date: string;
    recurrence: Recurrence;
};

/** An occurrence generated from a series; it has no row of its own. */
export type OccurrenceItem = Task & {
    kind: 'occurrence';
    seriesId: string;
    /** The generated date, which is also its `date`. */
    occurrenceDate: string;
    /**
     * A later date of a series that counts from completion, as it would be if
     * the pending one were done today. View only: every mutation refuses it.
     */
    projected?: true;
    /** With `projected`: the id of the pending item it follows. */
    pendingId?: string;
};

/** An exception row: an occurrence that was changed, moved or deleted. */
export type ExceptionItem = Task & {
    kind: 'exception';
    seriesId: string;
    /** The generated date it replaces (`date` is where it is now). */
    occurrenceDate: string;
};

/** What the planner shows and what the repository accepts as a target. */
export type PlannerTask =
    | PlainItem
    | SeriesItem
    | OccurrenceItem
    | ExceptionItem;

const OCCURRENCE_ID = /^(.+):(\d{4}-\d{2}-\d{2})$/;

/** The deterministic id of a generated occurrence. */
export function occurrenceId(seriesId: string, date: string): string {
    return `${seriesId}:${date}`;
}

/** Splits an occurrence id; null for the id of a row. */
export function parseOccurrenceId(
    id: string,
): { seriesId: string; date: string } | null {
    const match = OCCURRENCE_ID.exec(id);

    return match ? { seriesId: match[1], date: match[2] } : null;
}

/** Wraps a row in its view model. */
export function toItem(task: Task): PlannerTask {
    if (task.recurrence !== null && task.date !== null) {
        return {
            ...task,
            kind: 'series',
            date: task.date,
            recurrence: task.recurrence,
        };
    }

    if (task.series_id !== null && task.occurrence_date !== null) {
        return {
            ...task,
            kind: 'exception',
            seriesId: task.series_id,
            occurrenceDate: task.occurrence_date,
        };
    }

    return { ...task, kind: 'task' };
}

const DATE_KEY = /^\d{4}-\d{2}-\d{2}$/;

/** Whether `value` is a valid `every` of a daily rule: 1 to 365 days. */
export function isValidEvery(value: unknown): value is number {
    return (
        Number.isInteger(value) &&
        (value as number) >= 1 &&
        (value as number) <= MAX_EVERY_DAYS
    );
}

type CompletionRecurrence = Extract<Recurrence, { type: 'daily' }> & {
    from: 'completion';
};

/** Whether the rule counts from the day each occurrence was completed. */
export function countsFromCompletion(
    recurrence: Recurrence | null,
): recurrence is CompletionRecurrence {
    return recurrence?.type === 'daily' && recurrence.from === 'completion';
}

/**
 * Validates a rule and puts it in the contract's canonical form (weekdays
 * unique and sorted, `until` only when set), so the server never refuses it.
 * Throws on a rule that is invalid or would never produce an occurrence from
 * `anchorDate` on.
 */
export function normalizeRecurrence(
    recurrence: Recurrence,
    anchorDate: string,
): Recurrence {
    const until = recurrence.until ?? null;

    if (until !== null && (!DATE_KEY.test(until) || until < anchorDate)) {
        throw new Error(`Invalid until date: ${until}.`);
    }

    const end = until === null ? {} : { until };
    const counted: unknown = 'from' in recurrence ? recurrence.from : undefined;

    if (
        counted !== undefined &&
        (counted !== 'completion' || recurrence.type !== 'daily')
    ) {
        throw new Error('Only a daily rule can count from completion.');
    }

    if (recurrence.type === 'daily') {
        if (!isValidEvery(recurrence.every)) {
            throw new Error(
                `A daily rule needs a number of days from 1 to ${MAX_EVERY_DAYS}.`,
            );
        }

        const { every, from } = recurrence;

        return { type: 'daily', every, ...(from && { from }), ...end };
    }

    if (recurrence.type === 'weekly') {
        const weekdays = [...new Set(recurrence.weekdays)].sort(
            (a, b) => a - b,
        );

        if (
            weekdays.length === 0 ||
            weekdays.some((day) => !Number.isInteger(day) || day < 1 || day > 7)
        ) {
            throw new Error('A weekly rule needs ISO weekdays from 1 to 7.');
        }

        return { type: 'weekly', weekdays, ...end };
    }

    if (
        recurrence.type !== 'monthly' ||
        !Number.isInteger(recurrence.day) ||
        recurrence.day < 1 ||
        recurrence.day > 31
    ) {
        throw new Error('A monthly rule needs a day from 1 to 31.');
    }

    return { type: 'monthly', day: recurrence.day, ...end };
}

/**
 * Whether `date` matches the rule of a series anchored at `anchor`, ignoring
 * the start and `until`. Only a daily rule counts from the anchor; it never
 * matches before it. Not for the occurrences of a series that counts from
 * completion, past its first one: see `completionPending`.
 */
export function matchesRule(
    recurrence: Recurrence,
    anchor: string,
    date: string,
): boolean {
    if (recurrence.type === 'daily') {
        const days = daysBetween(anchor, date);

        return days >= 0 && days % recurrence.every === 0;
    }

    if (recurrence.type === 'weekly') {
        return recurrence.weekdays.includes(isoWeekday(date));
    }

    return dayOfMonth(date) === Math.min(recurrence.day, daysInMonth(date));
}

/**
 * The first date from `anchor` on that `rule` produces, or `null` when it
 * ends before one (a daily rule matches the anchor itself; the others match
 * within two months).
 */
export function firstRuleDate(rule: Recurrence, anchor: string): string | null {
    for (let day = anchor, i = 0; i < 62; day = addDays(day, 1), i++) {
        if (rule.until && day > rule.until) {
            return null;
        }

        if (matchesRule(rule, anchor, day)) {
            return day;
        }
    }

    return null;
}

/**
 * Whether `date` is on or before the series' first occurrence (its anchor, or
 * the first date after it that the rule matches): a change from there is a
 * change to the whole series.
 */
export function startsSeries(series: SeriesItem, date: string): boolean {
    return (
        date <= (firstRuleDate(series.recurrence, series.date) ?? series.date)
    );
}

/** The occurrence of `series` on `date` (it does not check the rule). */
export function makeOccurrence(
    series: SeriesItem,
    date: string,
): OccurrenceItem {
    return {
        ...series,
        kind: 'occurrence',
        id: occurrenceId(series.id, date),
        date,
        someday_column: null,
        done: false,
        done_at: null,
        recurrence: null,
        series_id: series.id,
        occurrence_date: date,
        seriesId: series.id,
        occurrenceDate: date,
    };
}

/**
 * The exception row that counts for one occurrence. The server does not keep
 * (series_id, occurrence_date) unique, so two offline devices can each write
 * one; the newest `updated_at` wins, then the greater id. A deleted winner
 * hides the occurrence; the losers are never shown.
 */
export function winningException(rows: Task[]): Task | undefined {
    return rows.reduce<Task | undefined>((winner, row) => {
        if (winner === undefined) {
            return row;
        }

        const order = compareTimestamps(row.updated_at, winner.updated_at);

        return order > 0 || (order === 0 && row.id > winner.id) ? row : winner;
    }, undefined);
}

/** The winning exception row of each occurrence date of a series. */
export function winningExceptions(
    seriesId: string,
    exceptions: Task[],
): Map<string, Task> {
    const byDate = new Map<string, Task[]>();

    exceptions.forEach((row) => {
        if (row.series_id === seriesId && row.occurrence_date !== null) {
            byDate.set(row.occurrence_date, [
                ...(byDate.get(row.occurrence_date) ?? []),
                row,
            ]);
        }
    });

    return new Map(
        [...byDate].map(([date, rows]) => [
            date,
            winningException(rows) as Task,
        ]),
    );
}

/** The day a done or deleted exception counts from (see `completionPending`). */
export function baseDay(row: Task, occurrenceDate: string): string {
    const doneAt =
        row.done && row.done_at !== null ? new Date(row.done_at) : null;

    // `done_at` is a UTC instant; the day is the user's local one.
    return doneAt !== null && !Number.isNaN(doneAt.getTime())
        ? toDateKey(doneAt)
        : occurrenceDate;
}

/**
 * The one item still to do of a series that counts from completion, or null
 * when the series is over. Nothing about it is stored; it follows from the
 * winning exceptions (`exceptions` must hold all of them, any date):
 *
 * - The undone exception with the smallest occurrence date, wherever it was
 *   moved (Someday, or past `until`, included).
 * - Without one, an occurrence `every` days after the latest day one was done
 *   (or skipped: its own date). That can be before the anchor, when the first
 *   one was done early. The first one is on the anchor.
 *
 * A series whose `until` is its own date has room for the first one only, so
 * once it has an exception it generates nothing. Splits end a series that way
 * (`endKeepingDone`), and no change to its history brings it back.
 */
export function completionPending(
    series: SeriesItem,
    exceptions: Task[],
): OccurrenceItem | ExceptionItem | null {
    if (!countsFromCompletion(series.recurrence) || series.deleted_at) {
        return null;
    }

    const { every, until } = series.recurrence;
    const winners = winningExceptions(series.id, exceptions);
    let undone: ExceptionItem | null = null;
    let last: string | null = null;

    for (const [occurrenceDate, row] of winners) {
        const item = toItem(row);

        if (item.done || item.deleted_at !== null) {
            const day = baseDay(item, occurrenceDate);

            last = last === null ? day : maxDateKey(last, day);
        } else if (
            item.kind === 'exception' &&
            (undone === null || occurrenceDate < undone.occurrenceDate)
        ) {
            undone = item;
        }
    }

    if (undone !== null) {
        return undone;
    }

    if (last !== null && until === series.date) {
        return null;
    }

    let next = last === null ? series.date : addDays(last, every);

    // The date may already stand for another occurrence (done early, or twice
    // in a day).
    while (winners.has(next)) {
        next = addDays(next, 1);
    }

    return until && next > until ? null : makeOccurrence(series, next);
}

/** What `expandSeries` and the range queries can add. */
export type ExpandOptions = {
    /**
     * Today ('YYYY-MM-DD'): also project the later dates of series that count
     * from completion, as `projected` occurrences.
     */
    projectFrom?: string;
};

/** The occurrences of a series that counts from completion, in a range. */
function expandCompletionSeries(
    series: SeriesItem,
    exceptions: Task[],
    rangeStart: string,
    rangeEnd: string,
    { projectFrom }: ExpandOptions,
): OccurrenceItem[] {
    const pending = completionPending(series, exceptions);
    const items: OccurrenceItem[] = [];

    if (pending === null || !countsFromCompletion(series.recurrence)) {
        return items;
    }

    if (
        pending.kind === 'occurrence' &&
        pending.occurrenceDate >= rangeStart &&
        pending.occurrenceDate <= rangeEnd
    ) {
        items.push(pending);
    }

    if (projectFrom === undefined || pending.date === null) {
        return items;
    }

    const { every, until } = series.recurrence;
    const winners = winningExceptions(series.id, exceptions);
    const start = maxDateKey(pending.date, projectFrom);
    const last = minDateKey(until ?? rangeEnd, rangeEnd);
    // Jump to the range instead of walking there from `start`.
    const steps = Math.max(
        1,
        Math.ceil(daysBetween(start, rangeStart) / every),
    );

    for (
        let date = addDays(start, steps * every);
        date <= last;
        date = addDays(date, every)
    ) {
        if (!winners.has(date)) {
            items.push({
                ...makeOccurrence(series, date),
                projected: true,
                pendingId: pending.id,
            });
        }
    }

    return items;
}

/**
 * What a series contributes to the dates `rangeStart`–`rangeEnd` (inclusive):
 * its generated occurrences, except those an exception row replaces, plus its
 * live exceptions that sit in the range. A deleted exception hides its
 * occurrence; of duplicate exceptions only the winner counts
 * (`winningException`). `exceptions` may contain rows of other series; they
 * are ignored. A series that counts from completion generates only its pending
 * occurrence (and projections, see `ExpandOptions`) and needs all of its
 * exceptions, not just the range's. The result is not sorted.
 */
export function expandSeries(
    series: SeriesItem,
    exceptions: Task[],
    rangeStart: string,
    rangeEnd: string,
    options: ExpandOptions = {},
): Array<OccurrenceItem | ExceptionItem> {
    if (series.deleted_at !== null) {
        return [];
    }

    const winners = winningExceptions(series.id, exceptions);
    const items: Array<OccurrenceItem | ExceptionItem> = [];

    if (countsFromCompletion(series.recurrence)) {
        items.push(
            ...expandCompletionSeries(
                series,
                exceptions,
                rangeStart,
                rangeEnd,
                options,
            ),
        );
    } else {
        const first = maxDateKey(series.date, rangeStart);
        const last = minDateKey(series.recurrence.until ?? rangeEnd, rangeEnd);

        for (let date = first; date <= last; date = addDays(date, 1)) {
            if (
                matchesRule(series.recurrence, series.date, date) &&
                !winners.has(date)
            ) {
                items.push(makeOccurrence(series, date));
            }
        }
    }

    winners.forEach((row) => {
        const item = toItem(row);

        if (
            item.kind === 'exception' &&
            item.deleted_at === null &&
            item.date !== null &&
            item.date >= rangeStart &&
            item.date <= rangeEnd
        ) {
            items.push(item);
        }
    });

    return items;
}

/** Whether the planner shows `item` as a projection (view only). */
export function isProjected(
    item: Task,
): item is OccurrenceItem & { projected: true; pendingId: string } {
    return 'projected' in item && item.projected === true;
}

/** True for anything that belongs to a series. */
export function isRecurring(item: PlannerTask): boolean {
    return item.kind !== 'task';
}
