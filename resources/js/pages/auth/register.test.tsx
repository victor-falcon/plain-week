// @vitest-environment happy-dom
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import Register from './register';

let saasEnabled = false;
let savedTasks: number | undefined = 0;

vi.mock('@/hooks/use-saved-task-count', () => ({
    useSavedTaskCount: () => savedTasks,
}));

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({
        children,
        href,
    }: {
        children: React.ReactNode;
        href: string | { url: string };
    }) => <a href={typeof href === 'string' ? href : href.url}>{children}</a>,
    router: { visit: vi.fn() },
    usePage: () => ({ props: { saas: { enabled: saasEnabled } } }),
    Form: ({
        children,
    }: {
        children: (state: {
            processing: boolean;
            errors: Record<string, string>;
        }) => React.ReactNode;
    }) => (
        <form aria-label="Register">
            {children({ processing: false, errors: {} })}
        </form>
    ),
}));

const QUESTION = 'How did you hear about Plain Week?';

function renderPage(saas: boolean) {
    saasEnabled = saas;
    render(<Register passwordRules="minlength: 8;" />);
}

describe('Register', () => {
    afterEach(() => {
        cleanup();
        savedTasks = 0;
    });

    it('asks to save the week in SaaS mode, with the tasks ready to save', () => {
        savedTasks = 2;
        renderPage(true);

        expect(
            screen.getByRole('dialog', { name: 'Save your week' }),
        ).toBeTruthy();
        expect(
            screen.getByText(
                "Create your account so you don't lose it and have it on every device.",
            ),
        ).toBeTruthy();
        expect(screen.getByText('2 tasks ready to save')).toBeTruthy();
        expect(screen.queryByText(/Step 1 of 2/)).toBeNull();
    });

    it('leaves the count out without tasks, and outside SaaS mode', () => {
        renderPage(true);
        expect(screen.queryByText(/ready to save/)).toBeNull();
        cleanup();

        savedTasks = 4;
        renderPage(false);
        expect(
            screen.getByRole('dialog', { name: 'Create your account' }),
        ).toBeTruthy();
        expect(screen.queryByText(/ready to save/)).toBeNull();
    });

    it('asks how the user heard about Plain Week in SaaS mode', () => {
        renderPage(true);

        expect(screen.getByRole('combobox', { name: QUESTION })).toBeTruthy();
        expect(screen.getByText('Optional')).toBeTruthy();
    });

    it('does not ask when SaaS mode is off', () => {
        renderPage(false);

        expect(screen.queryByText(QUESTION)).toBeNull();
        expect(screen.queryByRole('combobox')).toBeNull();
    });

    it('sends the chosen answer with the form as a stable slug', async () => {
        const user = userEvent.setup();
        renderPage(true);

        await user.click(screen.getByRole('combobox', { name: QUESTION }));
        await user.click(
            await screen.findByRole('option', { name: 'Hacker News' }),
        );

        const form = screen.getByRole('form', { name: 'Register' });
        expect(
            new FormData(form as HTMLFormElement).get('referral_source'),
        ).toBe('hacker_news');
    });
});
