// @vitest-environment happy-dom
import {
    cleanup,
    render,
    screen,
    waitFor,
    within,
} from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useState } from 'react';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { KeyboardCursorProvider } from '@/components/planner/keyboard-cursor';
import { ScopePromptProvider } from '@/components/planner/scope-prompt';
import { TaskDialog } from '@/components/planner/task-dialog/task-dialog';
import { WeekGrid } from '@/components/planner/week-grid';
import { Toaster } from '@/components/ui/sonner';
import { TooltipProvider } from '@/components/ui/tooltip';
import { db, wipeLocalDatabase } from '@/lib/db/database';
import { parseDateKey } from '@/lib/db/dates';
import {
    createTask,
    listTasksIn,
    moveTask,
    setRecurrence,
} from '@/lib/db/tasks';
import type { Recurrence } from '@/lib/db/types';
import { occurrenceId } from '@/lib/recurrence/expand';
import { toastAction } from '@/test/toasts';

/** A Monday: the week on screen ends on Sunday 3 January. */
const TODAY = '2026-12-28';
const DAILY = { type: 'daily', every: 1, from: 'completion' } as const;
const LOCKED = 'Pills (repeats). Complete the previous one first';

function Planner() {
    const [openId, setOpenId] = useState<string | null>(null);
    const weekStart = parseDateKey(TODAY);

    return (
        <TooltipProvider>
            <ScopePromptProvider>
                <KeyboardCursorProvider
                    today={TODAY}
                    navigation={{
                        weekStart,
                        previousWeek: () => {},
                        nextWeek: () => {},
                        goToToday: () => {},
                    }}
                    onOpenTask={setOpenId}
                >
                    <WeekGrid
                        weekStart={weekStart}
                        today={TODAY}
                        onOpenTask={setOpenId}
                    />
                    <TaskDialog
                        taskId={openId}
                        onClose={() => setOpenId(null)}
                    />
                </KeyboardCursorProvider>
                <Toaster />
            </ScopePromptProvider>
        </TooltipProvider>
    );
}

async function repeating(text: string, rule: Recurrence, date = TODAY) {
    const task = await createTask({ text, date });
    await setRecurrence(task.id, rule);

    return task.id;
}

const locked = () => screen.queryAllByRole('button', { name: LOCKED });

/** Every row as stored, to check that nothing was written. */
const stored = async () => JSON.stringify(await db.tasks.toArray());

beforeEach(async () => {
    vi.useFakeTimers({ toFake: ['Date'] });
    vi.setSystemTime(new Date(`${TODAY}T12:00:00`));
    await wipeLocalDatabase();
});

afterEach(() => {
    cleanup();
    vi.useRealTimers();
});

describe('projected occurrences', () => {
    it('are locked and open the pending task', async () => {
        await repeating('Pills', DAILY);
        const user = userEvent.setup();
        render(<Planner />);

        await waitFor(() => expect(locked()).toHaveLength(6));
        const row = locked()[0].closest<HTMLElement>('[data-task-id]')!;
        // Only the button that opens the pending one.
        expect(within(row).getAllByRole('button')).toHaveLength(1);

        await user.click(locked()[2]);

        const dialog = await screen.findByRole('dialog', { name: 'Edit task' });
        await within(dialog).findByRole('button', {
            name: 'Date: Mon, 28 Dec 2026',
        });
    });

    it('take the cursor but no key changes them; Enter opens the pending one', async () => {
        await repeating('Pills', DAILY);
        const user = userEvent.setup();
        render(<Planner />);
        await waitFor(() => expect(locked()).toHaveLength(6));
        const before = await stored();

        await user.keyboard('jl');
        expect(document.activeElement).toBe(locked()[0]);

        await user.keyboard('x JKLHds');
        await user.keyboard('{Delete}m');

        expect(document.activeElement).toBe(locked()[0]);
        expect(screen.queryByRole('menu')).toBeNull();
        expect(screen.queryByRole('dialog')).toBeNull();
        expect(await stored()).toBe(before);

        await user.keyboard('{Enter}');
        await within(
            await screen.findByRole('dialog', { name: 'Edit task' }),
        ).findByRole('button', { name: 'Date: Mon, 28 Dec 2026' });
    });

    it('are stepped over when a task is reordered', async () => {
        const id = await repeating('Pills', DAILY);
        // The projection of Tuesday sorts between these two.
        await createTask({ text: 'Last', date: '2026-12-29' });
        const first = await createTask({ text: 'First', date: '2026-12-29' });
        const last = (await listTasksIn({ date: '2026-12-29' }))[0];
        await db.tasks.update(first.id, { position: 'Zz' });
        await db.tasks.update(last.id, { position: 'a5' });
        await db.tasks.update(id, { position: 'a1' });
        const user = userEvent.setup();
        render(<Planner />);
        await waitFor(() => expect(locked()).toHaveLength(6));

        await user.keyboard('jl');
        await user.keyboard('gg');
        expect(document.activeElement?.getAttribute('aria-label')).toBe(
            'First',
        );
        await user.keyboard('J');

        await waitFor(async () =>
            expect(
                (await listTasksIn({ date: '2026-12-29' })).map(
                    ({ text }) => text,
                ),
            ).toEqual(['Last', 'First']),
        );
    });
});

describe('completing a task that repeats after completion', () => {
    it('says the next date from the row, unlocks it, and Undo takes it back', async () => {
        await repeating('Pills', DAILY);
        const user = userEvent.setup();
        render(<Planner />);
        await waitFor(() => expect(locked()).toHaveLength(6));

        await user.click(screen.getByRole('button', { name: 'Mark as done' }));

        const undo = await toastAction('Done. Next: Tue, 29 Dec 2026');
        await waitFor(() => expect(locked()).toHaveLength(5));
        screen.getByRole('button', { name: 'Pills (repeats) (done)' });
        screen.getByRole('button', { name: 'Pills (repeats)' });

        await user.click(undo);

        await waitFor(() => expect(locked()).toHaveLength(6));
        expect(
            screen.queryByRole('button', { name: 'Pills (repeats) (done)' }),
        ).toBeNull();
    });

    it('says it from the keyboard and the dialog, until it is un-completed', async () => {
        // A date of its own: Sonner keeps toasts across tests.
        const NEXT = 'Done. Next: Wed, 30 Dec 2026';
        await repeating('Pills', { ...DAILY, every: 2 });
        const user = userEvent.setup();
        render(<Planner />);
        await waitFor(() => expect(locked()).toHaveLength(3));

        await user.keyboard('jx');
        await toastAction(NEXT);
        await user.keyboard('x');
        await waitFor(() => expect(screen.queryByText(NEXT)).toBeNull());

        await user.keyboard('{Enter}');
        const dialog = await screen.findByRole('dialog', { name: 'Edit task' });
        await user.click(
            within(dialog).getByRole('button', { name: 'Mark as done' }),
        );
        await toastAction(NEXT);
    });

    it('says nothing for fixed dates or when nothing comes next', async () => {
        await repeating('Fixed', { type: 'daily', every: 21 });
        await repeating('Over', { ...DAILY, every: 5, until: TODAY });
        const user = userEvent.setup();
        render(<Planner />);

        for (const text of ['Fixed', 'Over']) {
            const row = (
                await screen.findByRole('button', { name: `${text} (repeats)` })
            ).closest<HTMLElement>('[data-task-id]')!;
            await user.click(
                within(row).getByRole('button', { name: 'Mark as done' }),
            );
            await screen.findByRole('button', {
                name: `${text} (repeats) (done)`,
            });
        }

        // Longer than the query behind the toast takes.
        await new Promise((resolve) => setTimeout(resolve, 100));
        // The dates the two would have: older tests' toasts can still show.
        expect(screen.queryByText(/Next: .*(18|2) Jan 2027/)).toBeNull();
    });
});

describe('the "Counting from" choice', () => {
    async function openPicker(name: string, summary: string) {
        const user = userEvent.setup();
        render(<Planner />);
        await user.click(await screen.findByRole('button', { name }));
        const dialog = await screen.findByRole('dialog', { name: 'Edit task' });
        await user.click(
            await within(dialog).findByRole('button', { name: summary }),
        );

        return user;
    }

    const choice = (name: string) =>
        within(screen.getByRole('radiogroup', { name: 'Counting from' }))
            .getByRole('radio', { name })
            .getAttribute('aria-checked');

    it('starts on Completion for a new daily rule and shows the next date', async () => {
        await createTask({ text: 'Haircut', date: TODAY });
        const user = await openPicker('Haircut', 'Repeat');

        await user.click(await screen.findByRole('radio', { name: 'Daily' }));
        expect(choice('Completion')).toBe('true');
        const days = screen.getByRole('spinbutton');
        await user.clear(days);
        await user.type(days, '21');
        await screen.findByText(
            'If you complete it today, the next one is on Mon, 18 Jan 2027.',
        );

        await user.click(screen.getByRole('radio', { name: 'Scheduled date' }));
        screen.getByText(
            'The next one is on Mon, 18 Jan 2027, whenever you complete this one.',
        );
    });

    it('starts on the stored choice', async () => {
        await repeating('Fixed', { type: 'daily', every: 21 });
        await openPicker('Fixed (repeats)', 'Repeat: Every 21 days');

        await screen.findByRole('radiogroup', { name: 'Counting from' });
        expect(choice('Scheduled date')).toBe('true');
    });

    it('starts the new rule where a moved occurrence is shown', async () => {
        const id = await repeating('Moved', { type: 'daily', every: 21 });
        await moveTask(occurrenceId(id, TODAY), { date: '2026-12-30' });
        const user = await openPicker(
            'Moved (repeats)',
            'Repeat: Every 21 days',
        );

        await user.click(
            await screen.findByRole('radio', { name: 'Completion' }),
        );
        await screen.findByText(
            'If you complete it on Wed, 30 Dec 2026, the next one is on Wed, 20 Jan 2027.',
        );
        await user.click(screen.getByRole('button', { name: 'Apply' }));

        await waitFor(async () =>
            expect(
                (await db.tasks.toArray()).find(
                    (row) => row.recurrence && row.deleted_at === null,
                ),
            ).toMatchObject({
                date: '2026-12-30',
                recurrence: { type: 'daily', every: 21, from: 'completion' },
            }),
        );
    });
});
