import { useSortable } from '@dnd-kit/sortable';
import { CircleCheck, GripVertical, Repeat } from 'lucide-react';
import { useEffect, useRef } from 'react';
import { toast } from 'sonner';
import {
    CURSOR_ROW_CLASS,
    useCursorFocus,
    useKeyboardCursor,
} from '@/components/planner/keyboard-cursor';
import { usePlannerDnd } from '@/components/planner/planner-dnd';
import { useScopedAction } from '@/components/planner/scope-prompt';
import { ShortcutHint } from '@/components/planner/shortcut-hint';
import {
    TaskContextMenu,
    TaskMenuButton,
} from '@/components/planner/task-context-menu';
import type { TaskContextMenuActions } from '@/components/planner/task-context-menu';
import { Button } from '@/components/ui/button';
import {
    Tooltip,
    TooltipContent,
    TooltipTrigger,
} from '@/components/ui/tooltip';
import { useSeries } from '@/hooks/use-tasks';
import type { TaskPlacement } from '@/lib/db/tasks';
import type { TaskDragData } from '@/lib/planner/drop';
import { summarizeRecurrence } from '@/lib/planner/repeat';
import {
    SOMEDAY_MOVE,
    deleteWithUndo,
    duplicateWithToast,
    moveWithUndo,
    nextWeekMove,
    setTaskColor,
    tomorrowMove,
} from '@/lib/planner/task-actions';
import { TASK_COLOR_STYLES } from '@/lib/planner/task-colors';
import { t } from '@/lib/i18n';
import { isTouchPlanner } from '@/lib/platform';
import { isRecurring } from '@/lib/recurrence/expand';
import type { OccurrenceItem, PlannerTask } from '@/lib/recurrence/expand';
import { cn } from '@/lib/utils';
import { LinkedText } from './linked-text';

type Props = {
    task: PlannerTask;
    /** The list the row is in, and its tasks in display order (for drops). */
    placement: TaskPlacement;
    tasks: PlannerTask[];
    /** The keyboard cursor is on this task. */
    isCursor?: boolean;
    /** Just added from a phone: highlighted for a moment. */
    isJustAdded?: boolean;
    /** Opens the task (click, Enter or Space on its text). */
    onOpen: (taskId: string) => void;
    onToggleDone: (taskId: string) => void;
    className?: string;
};

type TaskRepeat = {
    /** Shown with the repeat icon: it belongs to a live series. */
    repeats: boolean;
    /** "Every Mon, Wed"; `null` until the series has loaded. */
    summary: string | null;
};

/**
 * Whether a row belongs to a live series, and its rule in words. An exception
 * whose series is gone is a one-off task now.
 */
function useTaskRepeat(task: PlannerTask): TaskRepeat {
    const series = useSeries(isRecurring(task) ? task : null);

    return {
        repeats:
            task.kind === 'occurrence' ||
            (task.kind === 'exception' && Boolean(series)),
        summary: series ? summarizeRecurrence(series.recurrence) : null,
    };
}

/** The text button of a row; see `TaskRow` for its focus look. */
const OPEN_BUTTON_CLASS =
    'h-auto min-w-0 flex-1 items-start justify-start gap-0 self-stretch rounded-none border-0 px-0 py-2 text-start text-base font-normal whitespace-normal text-inherit hover:bg-transparent hover:text-inherit focus-visible:border-transparent focus-visible:ring-0 active:not-aria-[haspopup]:translate-y-0 lg:text-sm dark:hover:bg-transparent';

/** The repeat icon, with the rule in a tooltip ("Every Mon, Wed"). */
function RepeatIcon({ summary }: { summary: string | null }) {
    // A span carries the tooltip: buttons turn off pointer events on icons.
    const icon = (
        <span
            data-testid="repeat-icon"
            className="ms-1.5 mt-1.5 flex shrink-0 opacity-70"
        >
            <Repeat aria-hidden className="size-3" />
        </span>
    );

    return summary ? (
        <Tooltip>
            <TooltipTrigger asChild>{icon}</TooltipTrigger>
            <TooltipContent>{summary}</TooltipContent>
        </Tooltip>
    ) : (
        icon
    );
}

function TaskLabelView({
    task,
    repeat,
    projected = false,
}: {
    task: PlannerTask;
    repeat: TaskRepeat;
    /** Translucent, for a projected occurrence. */
    projected?: boolean;
}) {
    const color = TASK_COLOR_STYLES[task.color];
    const pill = projected ? color.projectedPill : color.pill;
    // A colored pill keeps a gap from the time pill or repeat icon before it;
    // text without a pill already sits clear of them through its padding.
    const afterBadge = Boolean(pill) && (Boolean(task.time) || repeat.repeats);

    // The parent aligns items to the top, so the time pill and repeat icon
    // are nudged down to sit centered on the text's first (24px) line.
    return (
        <>
            {task.time && (
                <span className="ms-1.5 mt-px shrink-0 rounded-full border border-current px-1.5 text-xs leading-5 tabular-nums">
                    {task.time}
                </span>
            )}
            {repeat.repeats && <RepeatIcon summary={repeat.summary} />}
            {/* Wraps up to three lines. A colored pill gets 2px of vertical
                padding, cancelled by a negative margin so the row stays 42px,
                and a 14px radius: half its 28px height, so one line is a
                capsule, while the 10px side padding keeps a wrapped block's
                text clear of its corners. Plain text keeps its 6px inset. */}
            <span
                className={cn(
                    'line-clamp-3 min-w-0 leading-6 wrap-anywhere whitespace-normal',
                    pill,
                    pill ? '-my-0.5 rounded-xl px-2.5 py-0.5' : 'px-1.5',
                    afterBadge && 'ms-1',
                    task.done && 'line-through',
                    task.done && pill && 'opacity-50',
                )}
            >
                <LinkedText text={task.text} inButton />
            </span>
        </>
    );
}

/**
 * The task's time pill, repeat icon and text pill, as shown in a row (and the
 * drag overlay).
 */
export function TaskLabel({ task }: { task: PlannerTask }) {
    return <TaskLabelView task={task} repeat={useTaskRepeat(task)} />;
}

/**
 * One ruled row showing a task: a button with the text that opens it, and a
 * check button at the end that toggles completion (on hover or focus with a
 * mouse on desktop, always on mobile and touch screens).
 *
 * The whole row is draggable (mouse: after 5px of movement, so a click still
 * opens the task; touch: press, hold and move). For keyboard users a move
 * button, visible only while focused, picks the task up with Space or Enter.
 *
 * Right click or Shift+F10 / the context menu key open the task's context
 * menu. On a touch screen a long press only drags: the row's "more" button
 * (⋮) opens the same items instead.
 */
export function TaskRow({
    task,
    placement,
    tasks,
    isCursor = false,
    isJustAdded = false,
    onOpen,
    onToggleDone,
    className,
}: Props) {
    const openRef = useCursorFocus<HTMLButtonElement>(isCursor);
    // While the keyboard cursor is shown, keys act on its row, not on the
    // hovered one: only the cursor's row shows the hint then.
    const cursorShown = useKeyboardCursor() !== null;
    const repeat = useTaskRepeat(task);
    const label = [
        task.time,
        task.text,
        repeat.repeats ? t('planner.taskRepeats') : null,
        task.done ? t('planner.taskDone') : null,
    ]
        .filter(Boolean)
        .join(' ');
    const { setNodeRef, setActivatorNodeRef, listeners, attributes } =
        useSortable({
            id: task.id,
            data: {
                type: 'task',
                task,
                placement,
                tasks,
            } satisfies TaskDragData,
            attributes: { roleDescription: t('planner.movableTask') },
        });
    // Dimmed while dragged, and until the drop has been written.
    const isDragging = usePlannerDnd().activeId === task.id;
    const scoped = useScopedAction(task);
    // A finger is pressing the row: a long press must not open the
    // context menu (it is a drag), however the browser or Radix sends it.
    const touchPressed = useRef(false);
    const rowRef = useRef<HTMLDivElement | null>(null);

    // A task just added from a phone comes into view, clear of the notice
    // at the bottom of the screen (`scroll-mb-28`).
    useEffect(() => {
        if (isJustAdded) {
            rowRef.current?.scrollIntoView?.({ block: 'nearest' });
        }
    }, [isJustAdded]);
    const actions: TaskContextMenuActions = {
        onColorChange: (color) => {
            if (color !== task.color) {
                void scoped('edit', (scope) =>
                    setTaskColor(task.id, color, scope),
                );
            }
        },
        onMoveToTomorrow: () => moveWithUndo(task.id, tomorrowMove(task)),
        onMoveToNextWeek: () => moveWithUndo(task.id, nextWeekMove(task)),
        onMoveToSomeday: () => moveWithUndo(task.id, SOMEDAY_MOVE),
        onDuplicate: () => duplicateWithToast(task.id),
        onDelete: () =>
            void scoped('delete', (scope) => deleteWithUndo(task.id, scope)),
    };

    return (
        <TaskContextMenu task={task} {...actions}>
            <div
                ref={(row) => {
                    setNodeRef(row);
                    rowRef.current = row;
                }}
                data-task-id={task.id}
                data-cursor={isCursor || undefined}
                data-just-added={isJustAdded || undefined}
                {...listeners}
                onPointerDown={(event) => {
                    // Only presses on the row itself, not ones bubbling up
                    // the React tree from a portalled menu.
                    if (!event.currentTarget.contains(event.target as Node)) {
                        return;
                    }

                    touchPressed.current = event.pointerType === 'touch';

                    // Skips Radix's own 700 ms touch long press, which would
                    // open the menu under a held drag. Click and focus are
                    // unaffected; only the emulated mouse events are dropped.
                    if (touchPressed.current) {
                        event.preventDefault();
                    }
                }}
                onPointerUp={() => {
                    touchPressed.current = false;
                }}
                onPointerCancel={() => {
                    touchPressed.current = false;
                }}
                onContextMenu={(event) => {
                    // No menu from a long press (the browser sends one on
                    // Android) nor for the task being dragged.
                    if (touchPressed.current || isDragging) {
                        event.preventDefault();
                    }
                }}
                className={cn(
                    // At least one ruled row tall (42px), growing as the text
                    // wraps; controls sit on the first line.
                    'group/task relative flex min-h-row items-start gap-1 border-b border-border select-none [-webkit-touch-callout:none]',
                    task.done && 'text-muted-foreground',
                    isDragging && 'opacity-40',
                    // The keyboard cursor, or keyboard focus on the text
                    // button, scrolled clear of the sticky header on phones.
                    CURSOR_ROW_CLASS,
                    'max-lg:scroll-mt-20',
                    isJustAdded &&
                        'scroll-mb-28 bg-primary/10 before:pointer-events-none before:absolute before:inset-y-0 before:start-0 before:w-[3px] before:bg-primary',
                    className,
                )}
            >
                <Button
                    ref={openRef}
                    type="button"
                    variant="ghost"
                    data-task-open
                    aria-label={label}
                    onClick={() => onOpen(task.id)}
                    // Focus shows on the row as the cursor's look
                    // (`CURSOR_ROW_CLASS`), not as a ring on the button.
                    className={OPEN_BUTTON_CLASS}
                >
                    <TaskLabelView task={task} repeat={repeat} />
                    {/* Grows in on hover: it takes no room until then, and
                        a long text gives way to it instead of being covered. */}
                    <ShortcutHint
                        action="task.open"
                        size="row"
                        className={cn(
                            'ms-auto mt-0.5 max-w-0 overflow-hidden opacity-0 transition-[max-width,opacity] duration-200 group-data-cursor/task:max-w-8 group-data-cursor/task:opacity-100',
                            !cursorShown &&
                                'group-hover/task:max-w-8 group-hover/task:opacity-100',
                        )}
                    />
                </Button>
                <Button
                    ref={setActivatorNodeRef}
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    {...attributes}
                    aria-label={t('planner.moveTask', { text: task.text })}
                    className="sr-only mt-1 shrink-0 rounded-full hover:bg-transparent focus-visible:not-sr-only"
                >
                    <GripVertical className="size-5" />
                </Button>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    aria-label={
                        task.done
                            ? t('planner.markNotDone')
                            : t('planner.markDone')
                    }
                    aria-pressed={task.done}
                    onClick={() => onToggleDone(task.id)}
                    className={cn(
                        // Hidden until hover only for mouse users on desktop; touch
                        // screens of any size always show it.
                        'mt-1 shrink-0 rounded-full hover:bg-transparent lg:pointer-fine:opacity-0 lg:pointer-fine:group-hover/task:opacity-100 lg:pointer-fine:focus-visible:opacity-100',
                        task.done && 'lg:pointer-fine:opacity-100',
                    )}
                >
                    <CircleCheck
                        className={cn(
                            'size-5',
                            task.done &&
                                'fill-muted-foreground text-background',
                        )}
                    />
                </Button>
                <TaskMenuButton task={task} {...actions} />
            </div>
        </TaskContextMenu>
    );
}

/**
 * A later date of a task that repeats after completion, as it would be if the
 * pending one were done today: a translucent row that cannot be completed,
 * dragged or changed, and has no menu. Pressing it opens the pending task,
 * the one to complete first; its tooltip and name say so.
 *
 * It is still a drop target, so a task dropped on it lands next to the real
 * tasks around it.
 */
export function ProjectedTaskRow({
    task,
    placement,
    tasks,
    isCursor = false,
    onOpen,
}: Pick<Props, 'placement' | 'tasks' | 'isCursor' | 'onOpen'> & {
    task: OccurrenceItem & { pendingId: string };
}) {
    const openRef = useCursorFocus<HTMLButtonElement>(isCursor);
    const { setNodeRef } = useSortable({
        id: task.id,
        data: { type: 'task', task, placement, tasks } satisfies TaskDragData,
        disabled: { draggable: true },
    });
    const reason = t('planner.completePreviousFirst');
    const label = [task.time, task.text, t('planner.taskRepeats')]
        .filter(Boolean)
        .join(' ');

    return (
        <div
            ref={setNodeRef}
            data-task-id={task.id}
            data-projected
            data-cursor={isCursor || undefined}
            className={cn(
                'group/task relative flex min-h-row items-start border-b border-border text-foreground/70 select-none [-webkit-touch-callout:none]',
                CURSOR_ROW_CLASS,
                'max-lg:scroll-mt-20',
            )}
        >
            <Tooltip>
                <TooltipTrigger asChild>
                    <Button
                        ref={openRef}
                        type="button"
                        variant="ghost"
                        data-task-open
                        aria-label={t('planner.projectedTask', {
                            label,
                            reason,
                        })}
                        onClick={() => {
                            // No tooltip on touch: say why another day opens.
                            if (isTouchPlanner()) {
                                toast(reason);
                            }

                            onOpen(task.pendingId);
                        }}
                        className={OPEN_BUTTON_CLASS}
                    >
                        <TaskLabelView
                            task={task}
                            // No summary: the row has one tooltip, its own.
                            repeat={{ repeats: true, summary: null }}
                            projected
                        />
                    </Button>
                </TooltipTrigger>
                <TooltipContent>{reason}</TooltipContent>
            </Tooltip>
        </div>
    );
}
