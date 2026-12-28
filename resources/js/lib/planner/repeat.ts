import { parseDateKey } from '@/lib/db/dates';
import type { IsoWeekday, Recurrence, Task } from '@/lib/db/types';
import {
    addDays,
    dayOfMonth,
    isoWeekday,
    maxDateKey,
} from '@/lib/recurrence/dates';
import {
    baseDay,
    completionPending,
    countsFromCompletion,
    matchesRule,
    startsSeries,
    winningExceptions,
} from '@/lib/recurrence/expand';
import type { PlannerTask, SeriesItem } from '@/lib/recurrence/expand';
import { t } from '@/lib/i18n';
import { dateFormat, formatShortDate } from './format';

/** ISO weekdays in the order the picker shows them: weeks start on Monday. */
export const ISO_WEEKDAYS: IsoWeekday[] = [1, 2, 3, 4, 5, 6, 7];

/** Any Monday (UTC): ISO weekday n is n - 1 days after it. */
const A_MONDAY_MS = Date.UTC(2026, 9, 12);
const DAY_MS = 86_400_000;

function weekdayDate(weekday: IsoWeekday): Date {
    return new Date(A_MONDAY_MS + (weekday - 1) * DAY_MS);
}

/** "Mon" (or "Monday" with `long`). */
export function weekdayName(
    weekday: IsoWeekday,
    style: 'short' | 'long' = 'short',
): string {
    return dateFormat({ weekday: style, timeZone: 'UTC' }).format(
        weekdayDate(weekday),
    );
}

/**
 * The date a new rule starts from: for an occurrence or exception, the date
 * it was generated for (a new rule splits its series there), or where it is
 * now when its `series` or the new `rule` counts from completion; for anything
 * else, its own date. `null` for a Someday task, which cannot repeat.
 */
export function repeatAnchor(
    item: PlannerTask,
    series: SeriesItem | null = null,
    rule: Recurrence | null = null,
): string | null {
    if (item.kind !== 'occurrence' && item.kind !== 'exception') {
        return item.date;
    }

    return countsFromCompletion(series?.recurrence ?? null) ||
        countsFromCompletion(rule)
        ? (item.date ?? item.occurrenceDate)
        : item.occurrenceDate;
}

/**
 * Whether a change to this item can apply to "only this task" or "this and
 * all future": an occurrence, or an exception whose series still exists
 * (`series` is the item's loaded series; `undefined` while loading). A plain
 * task, a series row and an exception whose series is gone have no scope.
 */
export function asksScope(
    item: PlannerTask,
    series: SeriesItem | null | undefined,
): boolean {
    return (
        item.kind === 'occurrence' ||
        (item.kind === 'exception' && series !== null)
    );
}

/**
 * Whether the item is its series' first occurrence (or comes before it): a
 * change to the rule from there changes the whole series, so there is no
 * scope to ask.
 */
export function isSeriesStart(item: PlannerTask, series: SeriesItem): boolean {
    const anchor = repeatAnchor(item);

    return anchor !== null && startsSeries(series, anchor);
}

/**
 * A React key that survives an occurrence's first change, when it becomes an
 * exception row with a new id (focus and row state stay put).
 */
export function rowKey(item: PlannerTask): string {
    return item.kind === 'occurrence' || item.kind === 'exception'
        ? `${item.seriesId}:${item.occurrenceDate}`
        : item.id;
}

/** What the repeat picker edits; `kind: 'never'` means no rule. */
export type RepeatDraft = {
    kind: 'never' | 'daily' | 'weekly' | 'monthly';
    /** Days between occurrences of a daily rule. */
    every: number;
    /** What a daily rule counts from; `null` is the scheduled date. */
    from: 'completion' | null;
    weekdays: IsoWeekday[];
    day: number;
    until: string | null;
};

/** The "every N days" a new daily rule starts with. */
export const DEFAULT_EVERY_DAYS = 2;

/**
 * The picker's starting state: the current rule, or, for a task that does not
 * repeat yet, "Never" with the anchor's weekday and day of the month ready, so
 * the task never disappears from its own day. A daily rule that is not stored
 * yet counts from completion.
 */
export function repeatDraft(
    anchor: string,
    current: Recurrence | null,
): RepeatDraft {
    const draft: RepeatDraft = {
        kind: 'never',
        every: DEFAULT_EVERY_DAYS,
        from: 'completion',
        weekdays: [isoWeekday(anchor)],
        day: dayOfMonth(anchor),
        until: current?.until ?? null,
    };

    if (current?.type === 'daily') {
        return {
            ...draft,
            kind: 'daily',
            every: current.every,
            from: current.from ?? null,
        };
    }

    if (current?.type === 'weekly') {
        return { ...draft, kind: 'weekly', weekdays: current.weekdays };
    }

    if (current?.type === 'monthly') {
        return { ...draft, kind: 'monthly', day: current.day };
    }

    return draft;
}

/** The rule a draft stands for (`null`: no repeat). */
export function draftToRecurrence(draft: RepeatDraft): Recurrence | null {
    const end = draft.until === null ? {} : { until: draft.until };

    if (draft.kind === 'daily') {
        return {
            type: 'daily',
            every: draft.every,
            ...(draft.from && { from: draft.from }),
            ...end,
        };
    }

    if (draft.kind === 'weekly') {
        return {
            type: 'weekly',
            weekdays: [...draft.weekdays].sort((a, b) => a - b),
            ...end,
        };
    }

    if (draft.kind === 'monthly') {
        return { type: 'monthly', day: draft.day, ...end };
    }

    return null;
}

/** Whether two rules repeat the same way (weekday order ignored). */
export function sameRecurrence(
    a: Recurrence | null,
    b: Recurrence | null,
): boolean {
    if (a === null || b === null) {
        return a === b;
    }

    if ((a.until ?? null) !== (b.until ?? null)) {
        return false;
    }

    if (a.type === 'daily' && b.type === 'daily') {
        return a.every === b.every && a.from === b.from;
    }

    if (a.type === 'weekly' && b.type === 'weekly') {
        const sorted = (days: IsoWeekday[]) =>
            [...new Set(days)].sort((x, y) => x - y).join();

        return sorted(a.weekdays) === sorted(b.weekdays);
    }

    return a.type === 'monthly' && b.type === 'monthly' && a.day === b.day;
}

/** What the picker says about the date after the task's (`nextRepeat`). */
export type NextRepeat = {
    /**
     * The day the task is taken to be done; `null` when it does not matter
     * (it is done already, or the rule follows the scheduled date).
     */
    doneOn: string | null;
    /** The next date; `null` when the rule ends before it. */
    date: string | null;
};

/**
 * The date that would come after `item` if the daily `rule` were applied to
 * it. Counting from completion, that depends on the day it is done: today, or
 * its own date when that is still to come. `exceptions` are all the rows of
 * its `series`; they matter while the rule stays as it is, since a changed
 * rule starts a new series on the item's date. `null` when there is no single
 * date to give.
 */
export function nextRepeat(
    item: PlannerTask,
    series: SeriesItem | null,
    exceptions: Task[],
    rule: Extract<Recurrence, { type: 'daily' }>,
    today: string,
): NextRepeat | null {
    const anchor = repeatAnchor(item, series, rule);

    if (anchor === null) {
        return null;
    }

    const kept = series !== null && sameRecurrence(rule, series.recurrence);
    const rows = kept ? exceptions : [];
    const start = kept ? series.date : anchor;

    // What was done after it may go to the new series, or not: the scope is
    // asked later.
    if (
        !kept &&
        item.done &&
        series !== null &&
        item.kind === 'exception' &&
        exceptions.some((row) => {
            const date = row.occurrence_date ?? '';

            return countsFromCompletion(series.recurrence)
                ? date !== item.occurrenceDate &&
                      baseDay(row, date) >= baseDay(item, item.occurrenceDate)
                : date > item.occurrenceDate;
        })
    ) {
        return null;
    }

    if (!countsFromCompletion(rule)) {
        const winners = winningExceptions(series?.id ?? '', rows);
        // Done, skipped or moved: not on that date any more.
        const isGone = (date: string) => {
            const row = winners.get(date);

            return (
                row !== undefined &&
                (row.done || row.deleted_at !== null || row.date !== date)
            );
        };
        const after = addDays(anchor, 1);
        // A new rule on a done task starts right after it, also in the past.
        let date = item.done && !kept ? after : maxDateKey(after, today);

        while (!matchesRule(rule, start, date) || isGone(date)) {
            date = addDays(date, 1);
        }

        return {
            doneOn: null,
            date: rule.until && date > rule.until ? null : date,
        };
    }

    const occurrenceDate =
        kept && item.kind !== 'task' && item.kind !== 'series'
            ? item.occurrenceDate
            : anchor;
    const doneOn = item.done ? null : maxDateKey(item.date ?? today, today);
    const seriesId = series?.id ?? item.id;
    const done: Task = {
        ...item,
        series_id: seriesId,
        occurrence_date: occurrenceDate,
        recurrence: null,
        done: true,
        done_at:
            doneOn === null ? item.done_at : parseDateKey(doneOn).toISOString(),
    };
    const next = completionPending(
        {
            ...(series ?? item),
            kind: 'series',
            id: seriesId,
            date: start,
            recurrence: rule,
            deleted_at: null,
        },
        [...rows.filter((row) => row.occurrence_date !== occurrenceDate), done],
    );

    // The next one is in Someday.
    if (next?.date === null) {
        return null;
    }

    return { doneOn, date: next?.date ?? null };
}

/**
 * A short human summary: "Every Mon, Wed", "Every day", "Every 21 days",
 * "21 days after done", "Monthly on day 31", plus ", until 31 Dec" when the rule ends.
 */
export function summarizeRecurrence(
    recurrence: Recurrence,
    today = new Date(),
): string {
    let summary: string;

    if (countsFromCompletion(recurrence)) {
        summary = t('task.repeatAfterDone', { count: recurrence.every });
    } else if (recurrence.type === 'daily') {
        summary = t('task.repeatEveryDays', { count: recurrence.every });
    } else if (recurrence.type === 'monthly') {
        summary = t('task.repeatMonthly', { day: recurrence.day });
    } else if (recurrence.weekdays.length === 7) {
        summary = t('task.repeatEveryDays', { count: 1 });
    } else {
        const days = ISO_WEEKDAYS.filter((day) =>
            recurrence.weekdays.includes(day),
        );
        summary = t('task.repeatWeekdays', {
            days: days
                .map((day) => weekdayName(day))
                .join(t('common.listSeparator')),
        });
    }

    return recurrence.until
        ? t('task.repeatUntil', {
              summary,
              date: formatShortDate(recurrence.until, today),
          })
        : summary;
}
