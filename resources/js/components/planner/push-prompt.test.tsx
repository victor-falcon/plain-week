// @vitest-environment happy-dom
import { act, cleanup, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import {
    afterEach,
    beforeEach,
    describe,
    expect,
    it,
    vi,
} from 'vite-plus/test';
import { Toaster } from '@/components/ui/sonner';
import { PUSH_PROMPT_KEY, pushPromptStore } from '@/lib/notifications/prompt';
import {
    VAPID_KEY,
    installFakePush,
    uninstallFakePush,
} from '@/test/fake-push';
import { memoryStorage } from '@/test/storage';
import { PushPrompt } from './push-prompt';

let props: {
    auth: { user: { id: number } | null };
    notifications: { enabled: boolean; vapidPublicKey: string | null };
};

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props }),
}));

const prompt = () =>
    screen.queryByRole('dialog', { name: 'Remind you before «Dentist»?' });

function renderPrompt(waiting = false) {
    const user = userEvent.setup();
    const view = render(
        <>
            <PushPrompt waiting={waiting} />
            <Toaster />
        </>,
    );

    return { user, view };
}

beforeEach(() => {
    props = {
        auth: { user: { id: 7 } },
        notifications: { enabled: true, vapidPublicKey: VAPID_KEY },
    };
    vi.stubGlobal('localStorage', memoryStorage());
});

afterEach(() => {
    cleanup();
    act(() => pushPromptStore.drop());
    uninstallFakePush();
});

describe('Push prompt', () => {
    it('asks about the first timed task', async () => {
        installFakePush();
        renderPrompt();

        act(() => pushPromptStore.offer('Dentist'));

        expect(await screen.findByText(/5 minutes before every/)).toBeTruthy();
        expect(prompt()).not.toBeNull();
        expect(document.activeElement?.textContent).toBe('Remind me');
    });

    it('turns notifications on with Remind me and never asks again here', async () => {
        const fake = installFakePush();
        const { user } = renderPrompt();

        act(() => pushPromptStore.offer('Dentist'));
        await user.click(
            await screen.findByRole('button', { name: 'Remind me' }),
        );

        expect(
            await screen.findByText('Notifications are on for this device.'),
        ).toBeTruthy();
        expect(fake.subscription).not.toBeNull();
        expect(prompt()).toBeNull();
        expect(localStorage.getItem(PUSH_PROMPT_KEY)).toBe('1');

        act(() => pushPromptStore.offer('Dentist'));
        expect(pushPromptStore.pending()).toBeNull();
    });

    it('asks again later when the browser question was dismissed unanswered', async () => {
        const fake = installFakePush();
        fake.promptAnswer = 'default';
        const { user } = renderPrompt();

        act(() => pushPromptStore.offer('Dentist'));
        await user.click(
            await screen.findByRole('button', { name: 'Remind me' }),
        );

        await waitFor(() => expect(prompt()).toBeNull());
        expect(localStorage.getItem(PUSH_PROMPT_KEY)).toBeNull();
    });

    it('remembers Not now on this device', async () => {
        const fake = installFakePush();
        const { user } = renderPrompt();

        act(() => pushPromptStore.offer('Dentist'));
        await user.click(
            await screen.findByRole('button', { name: 'Not now' }),
        );

        expect(prompt()).toBeNull();
        expect(fake.subscribe).not.toHaveBeenCalled();
        expect(localStorage.getItem(PUSH_PROMPT_KEY)).toBe('1');

        act(() => pushPromptStore.offer('Gym'));
        expect(pushPromptStore.pending()).toBeNull();
    });

    it('waits while the task dialog is open', async () => {
        installFakePush();
        const { view } = renderPrompt(true);

        act(() => pushPromptStore.offer('Dentist'));
        // Let the device check settle.
        await act(() => Promise.resolve());

        expect(prompt()).toBeNull();

        view.rerender(
            <>
                <PushPrompt waiting={false} />
                <Toaster />
            </>,
        );

        await waitFor(() => expect(prompt()).not.toBeNull());
    });

    it.each([
        ['guests', () => (props.auth.user = null), {}],
        [
            'an instance without Web Push',
            () =>
                (props.notifications = {
                    enabled: false,
                    vapidPublicKey: null,
                }),
            {},
        ],
        [
            'a subscribed browser',
            () => {},
            {
                subscribed: true,
                permission: 'granted' as NotificationPermission,
            },
        ],
        [
            'a browser that blocked notifications',
            () => {},
            { permission: 'denied' as NotificationPermission },
        ],
    ])(
        'never asks %s, and asks on a later task once it can',
        async (_, setUp, push) => {
            installFakePush(push);
            setUp();
            renderPrompt();

            act(() => pushPromptStore.offer('Dentist'));

            await waitFor(() => expect(pushPromptStore.pending()).toBeNull());
            expect(prompt()).toBeNull();
            expect(localStorage.getItem(PUSH_PROMPT_KEY)).toBeNull();
        },
    );
});
