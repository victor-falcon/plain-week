import { useDroppable } from '@dnd-kit/core';
import {
    SortableContext,
    verticalListSortingStrategy,
} from '@dnd-kit/sortable';
import { Fragment, useEffect, useLayoutEffect, useRef, useState } from 'react';
import { toast } from 'sonner';
import {
    useKeyboardCursor,
    useKeyboardCursorApi,
} from '@/components/planner/keyboard-cursor';
import { NewTaskRow } from '@/components/planner/new-task-row';
import type { NewTaskSubmitVia } from '@/components/planner/new-task-row';
import {
    listDroppableId,
    usePlannerDnd,
} from '@/components/planner/planner-dnd';
import { showTaskAddedToast } from '@/components/planner/task-added-toast';
import { ProjectedTaskRow, TaskRow } from '@/components/planner/task-row';
import { allowsNewTask } from '@/lib/billing/free-limit';
import { createTask } from '@/lib/db/tasks';
import type { TaskPlacement } from '@/lib/db/tasks';
import { pushPromptStore } from '@/lib/notifications/prompt';
import { isProjected } from '@/lib/recurrence/expand';
import type { PlannerTask } from '@/lib/recurrence/expand';
import { placementKey } from '@/lib/planner/drop';
import {
    formatFullWeekday,
    formatShortDate,
    formatWeekday,
} from '@/lib/planner/format';
import { rowKey } from '@/lib/planner/repeat';
import type { ListDropData } from '@/lib/planner/drop';
import type { ParsedNewTask } from '@/lib/planner/smart-input';
import { t } from '@/lib/i18n';
import { toggleDoneWithNext } from '@/lib/planner/task-actions';
import { isTouchPlanner } from '@/lib/platform';
import { cn } from '@/lib/utils';

type Props = {
    /** The day or the Someday list this list shows. */
    placement: TaskPlacement;
    /** Sorted tasks; `undefined` while the first local read is in progress. */
    tasks: PlannerTask[] | undefined;
    /** Accessible label of the empty row, e.g. "New task for Mon 12 Oct". */
    newTaskLabel: string;
    onOpenTask: (taskId: string) => void;
    className?: string;
};

/** How long a task added from a phone stays highlighted. */
const JUST_ADDED_MS = 1200;

/** The insertion line shown while a dragged task is over this spot. */
function DropIndicator() {
    return (
        <div data-drop-indicator className="relative h-0">
            <div className="absolute inset-x-0 -top-px z-[11] h-0.5 rounded-full bg-primary" />
        </div>
    );
}

/**
 * A ruled list: the tasks, then one empty row that appends new ones. Creating
 * with Enter keeps focus in that row, now below the new task, so typing can go
 * on. On a touch screen Enter closes the row instead (the keyboard goes away),
 * highlights the new task and offers to open it in a notice. On desktop the
 * list fills the rest of its cell: ruled lines carry on below the empty row to
 * the bottom (a click there focuses the empty row, a drop there lands at the
 * end of the list), and the list scrolls on its own when its tasks do not fit.
 */
export function TaskList({
    placement,
    tasks,
    newTaskLabel,
    onOpenTask,
    className,
}: Props) {
    const newTaskInput = useRef<HTMLInputElement>(null);
    const taskCount = tasks?.length ?? 0;
    const listKey = placementKey(placement);
    const listTasks = tasks ?? [];
    const { setNodeRef } = useDroppable({
        id: listDroppableId(listKey),
        data: {
            type: 'list',
            placement,
            tasks: listTasks,
        } satisfies ListDropData,
    });
    const { indicator } = usePlannerDnd();
    const indicatorBefore =
        indicator?.listKey === listKey ? indicator.beforeTaskId : undefined;
    const cursor = useKeyboardCursor();
    const { registerList, returnToList } = useKeyboardCursorApi();
    const cursorOnNewRow =
        cursor?.listKey === listKey && cursor.taskId === null;
    // The task just added from a phone, highlighted for a moment.
    const [justAdded, setJustAdded] = useState<string | null>(null);

    useEffect(() => {
        if (justAdded === null) {
            return;
        }

        const timer = setTimeout(() => setJustAdded(null), JUST_ADDED_MS);

        return () => clearTimeout(timer);
    }, [justAdded]);

    // Tell the keyboard cursor what this list shows.
    useLayoutEffect(() => {
        if (tasks !== undefined) {
            return registerList(listKey, { placement, tasks });
        }
    }, [registerList, listKey, placement, tasks]);

    // A new task pushes the empty row down: keep it in view while typing in
    // it, in a list that scrolls inside its cell (desktop).
    useLayoutEffect(() => {
        const input = newTaskInput.current;

        if (input !== null && document.activeElement === input) {
            input.scrollIntoView?.({ block: 'nearest' });
        }
    }, [taskCount]);

    const handleSubmit = (
        { text, date, time, color }: ParsedNewTask,
        input: string,
        via: NewTaskSubmitVia,
    ) => {
        const target = date === null ? placement : { ...placement, date };
        // A task dated elsewhere leaves this list: say where it went.
        const leavesList = date !== null && date !== placement.date;
        // On a touch screen Enter closes the row: the keyboard goes away
        // instead of asking for another task.
        const closesRow = via === 'enter' && isTouchPlanner();

        if (closesRow) {
            newTaskInput.current?.blur();
        }

        // A free account over its weekly limit: kept as a draft, the limit sheet opens.
        allowsNewTask({ text, date: target.date, time, color: color ?? 'none' })
            .then((allowed) =>
                allowed
                    ? createTask({
                          ...target,
                          text,
                          time,
                          ...(color && { color }),
                      })
                    : null,
            )
            .then((created) => {
                if (created === null) {
                    return;
                }

                // A reminder is what a time is for: offer notifications on this device.
                if (time) {
                    pushPromptStore.offer(text);
                }

                if (closesRow) {
                    setJustAdded(created.id);
                    showTaskAddedToast({
                        text,
                        where: placeName(target.date, leavesList),
                        onOpen: () => openAdded(created.id),
                    });
                } else if (leavesList) {
                    toast(
                        t('planner.addedTo', {
                            weekday: formatWeekday(date),
                            date: formatShortDate(date),
                        }),
                    );
                }
            })
            .catch(() => toast.error(t('planner.saveFailed', { text: input })));
    };

    // "Open" in the notice: bring the task into view, then open it.
    const openAdded = (taskId: string) => {
        document
            .querySelector(`[data-task-id="${CSS.escape(taskId)}"]`)
            ?.scrollIntoView?.({ block: 'center' });
        onOpenTask(taskId);
    };

    // Esc leaves the list and puts the keyboard cursor on its new-task row.
    const handleCancel = () => returnToList(listKey);

    const handleToggleDone = (taskId: string) => {
        toggleDoneWithNext(taskId).catch(() =>
            toast.error(t('planner.updateTaskFailed')),
        );
    };

    return (
        // On desktop the list scrolls inside its cell (its rows keep their
        // height); its 8px side padding leaves room for the lifted look of
        // the row being typed in.
        <div
            ref={setNodeRef}
            data-list={listKey}
            className={cn(
                'flex flex-col *:shrink-0 lg:-mx-2 lg:min-h-0 lg:flex-1 lg:[scrollbar-width:thin] lg:overflow-y-auto lg:px-2',
                className,
            )}
        >
            <SortableContext
                items={listTasks.map((task) => task.id)}
                strategy={verticalListSortingStrategy}
            >
                {listTasks.map((task, index) => (
                    <Fragment key={rowKey(task)}>
                        {indicatorBefore === task.id && <DropIndicator />}
                        {isProjected(task) ? (
                            <ProjectedTaskRow
                                task={task}
                                isCursor={cursor?.taskId === task.id}
                                placement={placement}
                                tasks={listTasks}
                                onOpen={onOpenTask}
                            />
                        ) : (
                            <TaskRow
                                task={task}
                                isCursor={cursor?.taskId === task.id}
                                isJustAdded={justAdded === task.id}
                                placement={placement}
                                tasks={listTasks}
                                onOpen={onOpenTask}
                                onToggleDone={handleToggleDone}
                            />
                        )}
                        {indicatorBefore === null &&
                            index === taskCount - 1 && <DropIndicator />}
                    </Fragment>
                ))}
            </SortableContext>
            {indicatorBefore === null && taskCount === 0 && <DropIndicator />}
            <NewTaskRow
                ref={newTaskInput}
                label={newTaskLabel}
                isCursor={cursorOnNewRow}
                onSubmit={handleSubmit}
                onCancel={handleCancel}
            />
            {/* Desktop: ruled lines down to the bottom of the cell. Pointer
                only; the empty row above is the keyboard's way in. */}
            <div
                aria-hidden
                data-list-filler
                onClick={() => newTaskInput.current?.focus()}
                className="min-h-0 flex-1 cursor-text bg-ruled max-lg:hidden"
            />
        </div>
    );
}

/**
 * Where a task went, for the "Task added" notice: "Monday", "Someday", or
 * with its date ("Thursday 31 Dec") when it left the list it was typed in.
 */
function placeName(date: string | null, leftList: boolean): string {
    if (date === null) {
        return t('planner.someday');
    }

    const weekday = formatFullWeekday(date);

    return leftList ? `${weekday} ${formatShortDate(date)}` : weekday;
}
