// @vitest-environment happy-dom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { InstallAppCard } from './install-app-card';

let saasEnabled = true;
let signedIn = false;

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: {
            saas: { enabled: saasEnabled },
            auth: { user: signedIn ? { id: 1 } : null },
        },
    }),
}));

const selfHostedHint = () =>
    document.querySelector('[data-test="install-app-self-hosted"]');

afterEach(() => {
    cleanup();
    saasEnabled = true;
    signedIn = false;
});

describe('InstallAppCard', () => {
    it('offers the App Store and shows Google Play as coming soon', () => {
        render(<InstallAppCard />);

        const appStore = screen.getByRole('link', {
            name: 'Download on the App Store',
        });
        expect(appStore.getAttribute('href')).toBe(
            'https://apps.apple.com/app/id6841374677',
        );
        expect(appStore.getAttribute('target')).toBe('_blank');

        const googlePlay = screen.getByRole('button', {
            name: 'Coming soon to Google Play',
        });
        expect((googlePlay as HTMLButtonElement).disabled).toBe(true);
    });

    it('keeps the browser install as the alternative', () => {
        render(<InstallAppCard />);

        expect(
            screen.getByRole('heading', {
                name: 'Or install it from the browser',
            }),
        ).toBeTruthy();
        expect(
            document.querySelector('[data-test="install-app-qr"]'),
        ).not.toBeNull();
    });

    it('tells signed-in users to log in on the phone', () => {
        signedIn = true;
        render(<InstallAppCard />);

        expect(
            screen.getByText(/Log in on your phone to see the same week\./),
        ).toBeTruthy();
    });

    it('tells guests their phone keeps its own planner', () => {
        render(<InstallAppCard />);

        expect(
            screen.getByText(/your phone keeps its own planner\./),
        ).toBeTruthy();
    });

    it('has no server hint on the hosted service', () => {
        render(<InstallAppCard />);

        expect(selfHostedHint()).toBeNull();
    });

    it('tells a self-hosted instance to point the app at this host', () => {
        saasEnabled = false;
        render(<InstallAppCard />);

        expect(selfHostedHint()?.textContent).toBe(
            `At sign-in in the app, choose your own server and enter ${window.location.host}.`,
        );
    });
});
