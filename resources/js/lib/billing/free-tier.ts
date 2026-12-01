import type { FreeSummary, OutboxEntry, Task } from '@/lib/db/types';

/**
 * A free account's weekly limit on new tasks (SaaS mode, no plan), as this
 * device estimates it. Pure: the server stays the only enforcer (a push
 * answers `limited`), so a wrong estimate costs a limit sheet shown early or
 * late, never a lost task. Same rule as the native apps (their decision D17):
 * the server's count, plus the new rows it has not seen yet.
 * See docs/saas.md#free-accounts for what the server counts.
 */

/**
 * The summary to trust among the ones known (the shared `account.free` prop,
 * the last push's `free`): among those whose week is still running, the
 * highest count (it only grows within a week). Their `resetsAt` may differ
 * by hours for the same week: the server learns the browser's time zone from
 * the sync's `X-Timezone`, so the page props of a new account can still use
 * the default zone. When every week is over, the latest one (its count no
 * longer applies, see `remainingNewTasks`).
 */
export function latestSummary(
    summaries: Array<FreeSummary | null | undefined>,
    now: Date,
): FreeSummary | null {
    const known = summaries.filter((summary): summary is FreeSummary =>
        Boolean(summary),
    );
    const running = known.filter((summary) => !isWeekOver(summary, now));
    const byCount = (a: FreeSummary, b: FreeSummary) =>
        b.createdThisWeek - a.createdThisWeek ||
        Date.parse(b.resetsAt) - Date.parse(a.resetsAt);
    const byWeek = (a: FreeSummary, b: FreeSummary) =>
        Date.parse(b.resetsAt) - Date.parse(a.resetsAt);

    return running.length > 0
        ? running.sort(byCount)[0]
        : (known.sort(byWeek)[0] ?? null);
}

/** A stored summary (`meta.free_summary`), or null when it has not that shape. */
export function asFreeSummary(value: unknown): FreeSummary | null {
    if (typeof value !== 'object' || value === null) {
        return null;
    }

    const { weeklyLimit, createdThisWeek, resetsAt } = value as Record<
        string,
        unknown
    >;

    return typeof weeklyLimit === 'number' &&
        typeof createdThisWeek === 'number' &&
        typeof resetsAt === 'string' &&
        !Number.isNaN(Date.parse(resetsAt))
        ? { weeklyLimit, createdThisWeek, resetsAt }
        : null;
}

/** Whether the summary's week is over (its `resetsAt` has passed). */
export function isWeekOver(summary: FreeSummary, now: Date): boolean {
    return Date.parse(summary.resetsAt) <= now.getTime();
}

/**
 * Whether a local row will count once it reaches the server: queued as a new
 * record (made on this device, never accepted by the server), live, made
 * after the account existed (a guest's and the demo tasks never count), and
 * standalone or an exception whose series this device does not have (the
 * server counts those like a new task).
 */
export function countsAsNew(
    task: Task,
    entry: OutboxEntry | undefined,
    accountCreatedAt: string,
    localSeriesIds: ReadonlySet<string>,
): boolean {
    if (!entry?.new_record || task.deleted_at !== null) {
        return false;
    }

    const created = Date.parse(task.created_at);
    const account = Date.parse(accountCreatedAt);

    if (!Number.isNaN(created) && !Number.isNaN(account) && created < account) {
        return false;
    }

    return task.series_id === null || !localSeriesIds.has(task.series_id);
}

/**
 * How many more tasks the account may create this week: the summary's limit
 * minus its count (0 once its week is over) and the rows that will count
 * once pushed (`countsAsNew`). Never negative.
 */
export function remainingNewTasks(
    summary: FreeSummary,
    pendingNew: number,
    now: Date,
): number {
    const counted = isWeekOver(summary, now) ? 0 : summary.createdThisWeek;

    return Math.max(0, summary.weeklyLimit - counted - pendingNew);
}

/**
 * How many tasks of the summary's week the account has made: the server's
 * count plus the ones not pushed yet, capped at the limit.
 */
export function usedNewTasks(
    summary: FreeSummary,
    pendingNew: number,
    now: Date,
): number {
    return summary.weeklyLimit - remainingNewTasks(summary, pendingNew, now);
}

/**
 * The percentage Monthly saves over paying Weekly for a month (52 weeks / 12),
 * rounded down, from the formatted prices ("7,99 €", "$2.99"). Both prices
 * are in the same currency with the same decimals, so their digits compare.
 * Null when it cannot be told or there is no saving.
 */
export function monthlySavingPercent(
    weeklyPrice: string,
    monthlyPrice: string,
): number | null {
    const weekly = Number(weeklyPrice.replace(/\D/g, ''));
    const monthly = Number(monthlyPrice.replace(/\D/g, ''));

    if (!weekly || !monthly) {
        return null;
    }

    const percent = Math.floor((1 - monthly / ((weekly * 52) / 12)) * 100);

    return percent > 0 ? percent : null;
}
