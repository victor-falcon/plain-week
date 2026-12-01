import { toast } from 'sonner';
import { toDateKey } from '@/lib/db/dates';
import { allowsNewTask } from '@/lib/billing/free-limit';
import { getSeries, queryTask } from '@/lib/db/queries';
import {
    createUndoLog,
    deleteTask,
    duplicateTask,
    moveTask,
    undoChanges,
    updateTask,
} from '@/lib/db/tasks';
import type { MoveTaskInput, Scope } from '@/lib/db/tasks';
import type { Task, TaskColor } from '@/lib/db/types';
import { isRecurring } from '@/lib/recurrence/expand';
import type { PlannerTask } from '@/lib/recurrence/expand';
import { placementLabel } from './drop';
import { asksScope } from './repeat';
import { nextWeekOf, tomorrowOf } from './quick-moves';
import { saveLocally } from './save-locally';
import { toastWithUndo } from './undo';
import { t } from '@/lib/i18n';

/**
 * The task actions shared by the task dialog and the task context menu. They
 * write to the local database without making the UI wait, and report a failed
 * write with a toast. The ones that return a promise resolve with the item that
 * now stands for the task, or `undefined` when the write failed (already
 * reported), so callers never need a `catch`.
 */

/**
 * Whether a change to this item has to ask "Only this task / This and all
 * future": an occurrence, or an exception whose series still exists. A plain
 * task, a series row or an orphaned exception has nothing to ask about.
 */
export async function needsScope(item: PlannerTask): Promise<boolean> {
    return asksScope(item, isRecurring(item) ? await getSeries(item) : null);
}

/** Runs a write; on failure shows `error` and resolves with `undefined`. */
function settle<T>(write: Promise<T>, error: string): Promise<T | undefined> {
    return write.catch(() => {
        toast.error(error);

        return undefined;
    });
}

export function setTaskColor(
    id: string,
    color: TaskColor,
    scope?: Scope,
): Promise<PlannerTask | undefined> {
    return settle(
        updateTask(id, { color }, { scope }),
        t('planner.updateTaskFailed'),
    );
}

/**
 * Quick moves. "Today" is read when the action runs, so a planner left open
 * overnight counts from the right day.
 */
export function tomorrowMove(task: Task): MoveTaskInput {
    return { date: tomorrowOf(task.date, toDateKey(new Date())) };
}

export function nextWeekMove(task: Task): MoveTaskInput {
    return { date: nextWeekOf(task.date, toDateKey(new Date())) };
}

/** To the end of the Someday list. */
export const SOMEDAY_MOVE: MoveTaskInput = { date: null };

/**
 * Moves a task (an occurrence: only this one) and says where it went in a
 * toast ("Moved to Tue 13 Oct.") whose "Undo" puts it back.
 */
export function moveWithUndo(
    id: string,
    move: MoveTaskInput,
): Promise<PlannerTask | undefined> {
    const undo = createUndoLog();

    return settle(
        moveTask(id, move, { undo }).then((moved) => {
            toastWithUndo(
                t('planner.movedTo', { place: placementLabel(move) }),
                () =>
                    saveLocally(undoChanges(undo), {
                        error: t('planner.undoMoveFailed'),
                    }),
            );

            return moved;
        }),
        t('planner.moveTaskFailed'),
    );
}

/**
 * Duplicates a task, unless a free account is over its weekly limit: then the
 * copy is kept as a draft and the limit sheet opens (resolves `undefined`).
 */
export function duplicateWithToast(id: string): Promise<Task | undefined> {
    return settle(
        queryTask(id)
            .then((task) =>
                task === null
                    ? true
                    : allowsNewTask({
                          text: task.text,
                          date: task.date,
                          time: task.time,
                          color: task.color,
                      }),
            )
            .then(async (allowed) => {
                if (!allowed) {
                    return undefined;
                }

                const copy = await duplicateTask(id);

                toast.success(t('planner.taskDuplicated'));

                return copy;
            }),
        t('planner.duplicateTaskFailed'),
    );
}

/**
 * Deletes at once and offers "Undo" in a toast, which puts back everything
 * the delete changed (with scope 'future', the ended series too).
 */
export function deleteWithUndo(
    id: string,
    scope?: Scope,
): Promise<Task | undefined> {
    const undo = createUndoLog();

    return settle(
        deleteTask(id, { scope, undo }).then((deleted) => {
            toastWithUndo(t('planner.taskDeleted'), () =>
                saveLocally(undoChanges(undo), {
                    error: t('planner.restoreTaskFailed'),
                }),
            );

            return deleted;
        }),
        t('planner.deleteTaskFailed'),
    );
}
