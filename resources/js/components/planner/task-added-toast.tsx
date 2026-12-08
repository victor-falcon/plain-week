import { CheckIcon } from 'lucide-react';
import { toast } from 'sonner';
import { Button } from '@/components/ui/button';
import { t } from '@/lib/i18n';
import { isIos } from '@/lib/platform';

/** How long the "Task added" notice stays up. */
export const TASK_ADDED_TOAST_MS = 4000;

/** One notice at a time: a newer task replaces it, so "Open" is the latest. */
const TOAST_ID = 'task-added';

type Look = 'ios' | 'android';

type Props = {
    look: Look;
    text: string;
    where: string;
    onOpen: () => void;
};

/**
 * The notice after adding a task on a phone, in the platform's own look: an
 * iOS banner (a translucent capsule, a check and an "Open" pill) or a
 * Material snackbar (inverse surface, one line, a text "Open" action). Sonner
 * renders it unstyled and announces it in its live region.
 */
function TaskAddedToast({ look, text, where, onOpen }: Props) {
    if (look === 'ios') {
        return (
            <div
                data-task-added-toast="ios"
                className="flex w-full items-center gap-3 rounded-[22px] bg-background/80 py-2.5 ps-3.5 pe-2.5 text-foreground shadow-xl ring-1 shadow-foreground/15 ring-foreground/10 backdrop-blur-xl backdrop-saturate-150"
            >
                <span
                    aria-hidden
                    className="flex size-7 shrink-0 items-center justify-center rounded-full bg-foreground text-background"
                >
                    <CheckIcon className="size-3.5" strokeWidth={3} />
                </span>
                <span className="flex min-w-0 flex-1 flex-col gap-px">
                    <span className="text-[15px] font-semibold">
                        {t('planner.taskAdded')}
                    </span>
                    <span className="truncate text-[13px] text-muted-foreground">
                        {t('planner.taskAddedWhere', { where, text })}
                    </span>
                </span>
                <Button
                    type="button"
                    onClick={onOpen}
                    aria-label={t('planner.openAddedTaskLabel', { text })}
                    className="h-9 shrink-0 rounded-full px-4 text-[15px] font-semibold"
                >
                    {t('planner.openAddedTask')}
                </Button>
            </div>
        );
    }

    return (
        <div
            data-task-added-toast="android"
            className="flex min-h-12 w-full items-center gap-2 rounded-[4px] bg-foreground ps-4 pe-2 text-background shadow-lg"
        >
            <span className="min-w-0 flex-1 truncate text-sm tracking-[0.01em]">
                {t('planner.taskAddedTo', { where })}
            </span>
            {/* Material's inverse primary: the primary color mixed toward
                the page, light on the dark surface and dark on the light one. */}
            <Button
                type="button"
                variant="ghost"
                onClick={onOpen}
                aria-label={t('planner.openAddedTaskLabel', { text })}
                className="h-10 shrink-0 rounded-full px-3 text-sm font-semibold tracking-[0.01em] text-[color-mix(in_oklab,var(--primary)_60%,var(--background))] hover:bg-background/10 hover:text-[color-mix(in_oklab,var(--primary)_60%,var(--background))] dark:hover:bg-background/10"
            >
                {t('planner.openAddedTask')}
            </Button>
        </div>
    );
}

/**
 * Says a task was added to `where` ("Monday", "Someday") and offers to open
 * it. iOS gets its banner look; Android and any other touch platform the
 * Material snackbar, with a short vibration.
 */
export function showTaskAddedToast({
    text,
    where,
    onOpen,
}: {
    text: string;
    where: string;
    onOpen: () => void;
}): void {
    const look: Look = isIos() ? 'ios' : 'android';

    if (look === 'android') {
        navigator.vibrate?.(10);
    }

    toast.custom(
        () => (
            <TaskAddedToast
                look={look}
                text={text}
                where={where}
                onOpen={() => {
                    toast.dismiss(TOAST_ID);
                    onOpen();
                }}
            />
        ),
        { id: TOAST_ID, duration: TASK_ADDED_TOAST_MS },
    );
}
