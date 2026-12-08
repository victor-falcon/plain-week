// @vitest-environment happy-dom
import { cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { useLiveQuery } from 'dexie-react-hooks';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    onTestFinished,
    vi,
} from 'vite-plus/test';
import { ScopePromptProvider } from '@/components/planner/scope-prompt';
import { TaskList } from '@/components/planner/task-list';
import { toast } from 'sonner';
import { Toaster } from '@/components/ui/sonner';
import { wipeLocalDatabase } from '@/lib/db/database';
import { createTask, listTasksIn } from '@/lib/db/tasks';
import { TOUCH_PLANNER_QUERY } from '@/lib/platform';

const DAY = '2026-10-12';
const LABEL = 'New task for Mon 12 Oct';

function Day({ onOpenTask = () => {} }: { onOpenTask?: (id: string) => void }) {
    const tasks = useLiveQuery(() => listTasksIn({ date: DAY }), []);

    return (
        <ScopePromptProvider>
            <TaskList
                placement={{ date: DAY }}
                tasks={tasks}
                newTaskLabel={LABEL}
                onOpenTask={onOpenTask}
            />
            <Toaster />
        </ScopePromptProvider>
    );
}

beforeEach(async () => {
    await wipeLocalDatabase();
});

afterEach(() => {
    cleanup();
    // Sonner keeps its toasts between renders.
    toast.dismiss();
});

describe('TaskList', () => {
    it('shows one empty row, then the ruled filler that focuses it', async () => {
        const user = userEvent.setup();
        render(<Day />);

        const input = screen.getByLabelText(LABEL);
        const filler =
            document.querySelector<HTMLElement>('[data-list-filler]')!;

        expect(filler.previousElementSibling?.contains(input)).toBe(true);
        expect(filler.getAttribute('aria-hidden')).toBe('true');

        await user.click(filler);

        expect(document.activeElement).toBe(input);
    });

    it('creates a task with Enter, with smart time, and keeps typing below it', async () => {
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('17:30 Gym{Enter}');

        const row = await screen.findByRole('button', { name: '17:30 Gym' });
        const [task] = await listTasksIn({ date: DAY });

        expect(task).toMatchObject({ text: 'Gym', time: '17:30' });
        expect(row.textContent).toContain('17:30');

        // Focus stays in the empty row, now right below the new task.
        const emptyRow = screen.getByLabelText(LABEL);
        expect(document.activeElement).toBe(emptyRow);
        expect(
            row
                .closest('[data-task-id]')
                ?.nextElementSibling?.contains(emptyRow),
        ).toBe(true);

        await user.keyboard('Read{Enter}');
        await screen.findByRole('button', { name: 'Read' });

        expect((await listTasksIn({ date: DAY })).map((t) => t.text)).toEqual([
            'Gym',
            'Read',
        ]);
    });

    it('keeps typing after Enter', async () => {
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('One{Enter}');
        await screen.findByRole('button', { name: 'One' });

        await waitFor(() =>
            expect(document.activeElement).toBe(screen.getByLabelText(LABEL)),
        );
        await user.keyboard('Two{Enter}');
        await screen.findByRole('button', { name: 'Two' });
    });

    it('cancels with Escape', async () => {
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('Nope{Escape}');

        expect(document.activeElement).not.toBe(screen.getByLabelText(LABEL));
        expect(await listTasksIn({ date: DAY })).toEqual([]);
    });

    it('leaves the list with Escape right after Enter', async () => {
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('One{Enter}{Escape}');
        await screen.findByRole('button', { name: 'One' });

        expect(document.activeElement).toBe(document.body);
    });

    describe('with a leading date', () => {
        beforeEach(() => {
            vi.useFakeTimers({ toFake: ['Date'] });
            vi.setSystemTime(new Date(2026, 9, 12, 9, 0));
        });

        afterEach(() => {
            vi.useRealTimers();
        });

        it('creates the task on that day, says where, and keeps the row', async () => {
            const user = userEvent.setup();
            render(<Day />);

            const row = screen.getByLabelText(LABEL);
            await user.click(row);
            await user.keyboard('14 oct 17:30 Gym{Enter}');

            expect(await screen.findByText('Added to Wed 14 Oct')).toBeTruthy();
            await waitFor(async () =>
                expect(await listTasksIn({ date: '2026-10-14' })).toEqual([
                    expect.objectContaining({ text: 'Gym', time: '17:30' }),
                ]),
            );
            expect(await listTasksIn({ date: DAY })).toEqual([]);
            expect(document.activeElement).toBe(row);
        });

        it('stays in the list when the date is this day', async () => {
            const user = userEvent.setup();
            render(<Day />);

            await user.click(screen.getByLabelText(LABEL));
            await user.keyboard('12 Oct Read{Enter}');

            await screen.findByRole('button', { name: 'Read' });
            expect(screen.queryByText('Added to Mon 12 Oct')).toBeNull();
        });

        it('says the year when the date is in another one', async () => {
            const user = userEvent.setup();
            render(<Day />);

            await user.click(screen.getByLabelText(LABEL));
            await user.keyboard('1 ene Trip{Enter}');

            expect(
                await screen.findByText('Added to Fri 1 Jan 2027'),
            ).toBeTruthy();
            expect(await listTasksIn({ date: '2027-01-01' })).toEqual([
                expect.objectContaining({ text: 'Trip' }),
            ]);
        });

        it('takes a Someday task out of Someday', async () => {
            const user = userEvent.setup();
            render(<Someday />);

            await user.click(screen.getAllByLabelText(SOMEDAY_LABEL)[0]);
            await user.keyboard('20 Oct Call{Enter}');

            expect(await screen.findByText('Added to Tue 20 Oct')).toBeTruthy();
            expect(await listTasksIn({ date: '2026-10-20' })).toEqual([
                expect.objectContaining({ text: 'Call' }),
            ]);
            expect(await listTasksIn({ date: null })).toEqual([]);
        });

        it('leaves a date in the middle of the text', async () => {
            const user = userEvent.setup();
            render(<Day />);

            await user.click(screen.getByLabelText(LABEL));
            await user.keyboard('Gym 31 Dec with Ana{Enter}');

            await screen.findByRole('button', { name: 'Gym 31 Dec with Ana' });
        });
    });

    it('creates the task when the row loses focus with text', async () => {
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('Blurred');
        await user.click(document.body);

        await screen.findByRole('button', { name: 'Blurred' });
    });

    it('ignores blank input', async () => {
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('   {Enter}');
        await user.click(document.body);

        expect(await listTasksIn({ date: DAY })).toEqual([]);
    });

    it('opens a task on click, Enter or Space', async () => {
        const task = await createTask({ text: 'Open me', date: DAY });
        const onOpenTask = vi.fn();
        const user = userEvent.setup();
        render(<Day onOpenTask={onOpenTask} />);

        const row = await screen.findByRole('button', { name: 'Open me' });
        await user.click(row);
        row.focus();
        await user.keyboard('{Enter}');
        await user.keyboard(' ');

        expect(onOpenTask).toHaveBeenCalledTimes(3);
        expect(onOpenTask).toHaveBeenCalledWith(task.id);
    });

    it('opens a link in the text in a new tab instead of the task', async () => {
        await createTask({ text: 'Read https://example.com/a', date: DAY });
        const onOpenTask = vi.fn();
        const open = vi.spyOn(window, 'open').mockReturnValue(null);
        const user = userEvent.setup();
        render(<Day onOpenTask={onOpenTask} />);

        await user.click(await screen.findByText('https://example.com/a'));

        expect(open).toHaveBeenCalledWith(
            'https://example.com/a',
            '_blank',
            'noopener,noreferrer',
        );
        expect(onOpenTask).not.toHaveBeenCalled();

        await user.click(screen.getByText('Read', { exact: false }));
        expect(onOpenTask).toHaveBeenCalledTimes(1);
        open.mockRestore();
    });

    it('toggles done without opening the task', async () => {
        await createTask({ text: 'Finish', date: DAY });
        const onOpenTask = vi.fn();
        const user = userEvent.setup();
        render(<Day onOpenTask={onOpenTask} />);

        await user.click(
            await screen.findByRole('button', { name: 'Mark as done' }),
        );

        await waitFor(async () => {
            expect((await listTasksIn({ date: DAY }))[0].done).toBe(true);
        });
        await screen.findByRole('button', { name: 'Mark as not done' });
        await screen.findByRole('button', { name: 'Finish (done)' });
        expect(onOpenTask).not.toHaveBeenCalled();
    });
});

const SOMEDAY_LABEL = 'New Someday task';

function Someday() {
    const tasks = useLiveQuery(() => listTasksIn({ date: null }), []);

    return (
        <ScopePromptProvider>
            <TaskList
                placement={{ date: null }}
                tasks={tasks}
                newTaskLabel={SOMEDAY_LABEL}
                onOpenTask={() => {}}
            />
            <Toaster />
        </ScopePromptProvider>
    );
}

describe('TaskList with tasks', () => {
    const list = () =>
        document.querySelector<HTMLElement>('[data-list="someday"]')!;

    it('keeps one empty row after the last task', async () => {
        render(<Someday />);

        expect(screen.getAllByLabelText(SOMEDAY_LABEL)).toHaveLength(1);

        for (const text of ['S0', 'S1', 'S2']) {
            await createTask({ text, date: null });
        }

        await screen.findByRole('button', { name: 'S2' });
        expect(screen.getAllByLabelText(SOMEDAY_LABEL)).toHaveLength(1);

        // No empty row sits between tasks.
        const order = [
            ...list().querySelectorAll('[data-task-id], [data-new-task-row]'),
        ].map((row) => (row.matches('[data-task-id]') ? 'task' : 'empty'));

        expect(order).toEqual(['task', 'task', 'task', 'empty']);
    });
});

describe('TaskList on a touch screen', () => {
    const IPHONE =
        'Mozilla/5.0 (iPhone; CPU iPhone OS 18_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.0 Mobile/15E148 Safari/604.1';
    const PIXEL =
        'Mozilla/5.0 (Linux; Android 15; Pixel 9) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0.0.0 Mobile Safari/537.36';

    function stubTouch(userAgent: string) {
        vi.spyOn(navigator, 'userAgent', 'get').mockReturnValue(userAgent);
        vi.stubGlobal(
            'matchMedia',
            vi.fn((query: string) => ({
                matches: query === TOUCH_PLANNER_QUERY,
                addEventListener: () => {},
                removeEventListener: () => {},
            })),
        );
    }

    afterEach(() => {
        vi.restoreAllMocks();
        vi.unstubAllGlobals();
    });

    it('closes the row on Enter, highlights the task and says where it went (iOS)', async () => {
        stubTouch(IPHONE);
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('Book flights{Enter}');

        const row = await screen.findByRole('button', { name: 'Book flights' });

        // The keyboard goes away: nothing keeps focus in the empty row.
        expect(document.activeElement).not.toBe(screen.getByLabelText(LABEL));
        expect(
            row.closest('[data-task-id]')?.hasAttribute('data-just-added'),
        ).toBe(true);

        const toast = await waitFor(() => {
            const found = document.querySelector('[data-task-added-toast]');
            expect(found).not.toBeNull();

            return found!;
        });

        expect(toast.getAttribute('data-task-added-toast')).toBe('ios');
        expect(toast.textContent).toContain('Task added');
        expect(toast.textContent).toContain('Monday · Book flights');
        expect(await listTasksIn({ date: DAY })).toHaveLength(1);
    });

    it('uses the Android snackbar and a short vibration elsewhere', async () => {
        stubTouch(PIXEL);
        const vibrate = vi.fn(() => true);
        Object.defineProperty(navigator, 'vibrate', {
            configurable: true,
            value: vibrate,
        });
        onTestFinished(() => {
            delete (navigator as { vibrate?: unknown }).vibrate;
        });
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('Pay rent{Enter}');

        const toast = await waitFor(() => {
            const found = document.querySelector('[data-task-added-toast]');
            expect(found).not.toBeNull();

            return found!;
        });

        expect(toast.getAttribute('data-task-added-toast')).toBe('android');
        expect(toast.textContent).toContain('Task added to Monday');
        expect(vibrate).toHaveBeenCalledWith(10);
    });

    it('says Someday for the Someday list', async () => {
        stubTouch(PIXEL);
        const user = userEvent.setup();
        render(<Someday />);

        await user.click(screen.getByLabelText(SOMEDAY_LABEL));
        await user.keyboard('Learn Rust{Enter}');

        expect(await screen.findByText('Task added to Someday')).toBeTruthy();
    });

    it('opens the added task from the notice', async () => {
        stubTouch(IPHONE);
        const onOpenTask = vi.fn();
        const user = userEvent.setup();
        render(<Day onOpenTask={onOpenTask} />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('Gym{Enter}');

        await user.click(
            await screen.findByRole('button', { name: 'Open Gym' }),
        );

        const [task] = await listTasksIn({ date: DAY });
        expect(onOpenTask).toHaveBeenCalledWith(task.id);
        await waitFor(() =>
            expect(
                document.querySelector('[data-task-added-toast]'),
            ).toBeNull(),
        );
    });

    it('keeps one notice, for the latest task', async () => {
        stubTouch(PIXEL);
        const user = userEvent.setup();
        render(<Day />);

        for (const text of ['First', 'Second']) {
            await user.click(screen.getByLabelText(LABEL));
            await user.keyboard(`${text}{Enter}`);
            await screen.findByRole('button', { name: text });
        }

        await screen.findByRole('button', { name: 'Open Second' });
        expect(
            document.querySelectorAll('[data-task-added-toast]'),
        ).toHaveLength(1);
    });

    it('names the date when the task leaves the list', async () => {
        stubTouch(PIXEL);
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('Gym 15 Oct{Enter}');

        // The next 15 Oct: its weekday and year depend on today.
        expect(
            await screen.findByText(/^Task added to \w+day 15 Oct/),
        ).toBeTruthy();
    });

    it('shows no notice when the row loses focus with text', async () => {
        stubTouch(IPHONE);
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('Blurred');
        await user.click(document.body);

        await screen.findByRole('button', { name: 'Blurred' });
        expect(document.querySelector('[data-task-added-toast]')).toBeNull();
    });
});

describe('TaskList on desktop', () => {
    it('keeps typing in the next empty row after Enter, without a notice', async () => {
        const user = userEvent.setup();
        render(<Day />);

        await user.click(screen.getByLabelText(LABEL));
        await user.keyboard('One{Enter}');
        await screen.findByRole('button', { name: 'One' });

        expect(document.activeElement).toBe(screen.getByLabelText(LABEL));
        expect(document.querySelector('[data-task-added-toast]')).toBeNull();
        expect(document.querySelector('[data-just-added]')).toBeNull();
    });
});
