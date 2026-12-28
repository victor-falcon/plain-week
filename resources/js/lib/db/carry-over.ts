import { compareTaskOrder } from './position';
import type { Task } from './types';

/**
 * Whether "Move unfinished tasks to today" moves the row `task`: a live,
 * unfinished, dated plain task from before `today`. Someday tasks have no date
 * to fall behind. Recurring tasks stay where they are: a series row only
 * anchors its rule, and an occurrence (or its exception row) belongs to its
 * date; the series shows up again on its next date anyway, so carrying would
 * duplicate it. The exception, the pending item of a series that counts from
 * completion, is not a row of its own yet: see `carryOverTasks`.
 */
export function isCarriedOver(task: Task, today: string): boolean {
    return (
        task.deleted_at === null &&
        !task.done &&
        task.date !== null &&
        task.date < today &&
        task.recurrence === null &&
        task.series_id === null
    );
}

/**
 * Oldest day first, then the order each day had (position). Only for tasks
 * that are carried over, so both have a date.
 */
export function compareCarryOverOrder(a: Task, b: Task): number {
    return (a.date ?? '').localeCompare(b.date ?? '') || compareTaskOrder(a, b);
}
