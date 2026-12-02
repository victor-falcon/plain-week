// @vitest-environment happy-dom
import { cleanup, render, screen } from '@testing-library/react';
import type { ComponentProps, ReactNode } from 'react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import Billing from './billing';

vi.mock('@inertiajs/react', () => ({
    Head: () => null,
    Link: ({ children, href }: { children: ReactNode; href: string }) => (
        <a href={href}>{children}</a>
    ),
    usePage: () => ({ props: { auth: { user: { id: 7 } }, account: null } }),
}));

vi.mock('@/hooks/use-checkout', () => ({
    useCheckout: () => ({ start: vi.fn(), pending: null }),
}));

type Props = ComponentProps<typeof Billing>;
type StorePurchase = NonNullable<Props['storePurchase']>;

const playMonthly: StorePurchase = {
    store: 'google_play',
    plan: 'monthly',
    state: 'active',
    expiresAt: '2027-01-15T10:00:00+00:00',
    purchasedAt: null,
    manageUrl:
        'https://play.google.com/store/account/subscriptions?sku=plainweek_monthly&package=com.example.plainweek',
};

function renderPage(props: Partial<Props>) {
    render(
        <Billing
            plan={null}
            lifetimeSince={null}
            subscription={null}
            storePurchase={null}
            renewingStoreSubscriptions={[]}
            hasStripeCustomer={false}
            lifetimeOffer={null}
            {...props}
        />,
    );
}

const currentPlan = () =>
    document.querySelector('[data-test="current-plan"]')?.textContent;
const manageLinks = () =>
    Array.from(
        document.querySelectorAll<HTMLAnchorElement>(
            '[data-test="manage-in-store"]',
        ),
    );
const renewingNotes = () =>
    Array.from(
        document.querySelectorAll('[data-test="store-also-renewing"] p'),
    ).map((note) => note.textContent);

afterEach(cleanup);

describe('Billing with a plan bought in a store', () => {
    it('links a Google Play subscription to its own page, in a new tab', () => {
        renderPage({ plan: 'monthly', storePurchase: playMonthly });

        expect(currentPlan()).toContain('Renews on January 15, 2027.');
        const [link] = manageLinks();
        expect(
            screen.getByRole('link', { name: /Manage in Google Play/ }),
        ).toBe(link);
        expect(link.textContent).toBe(
            'Manage in Google Play (opens in a new tab)',
        );
        expect(link.href).toBe(playMonthly.manageUrl);
        expect(link.target).toBe('_blank');
        expect(link.rel).toBe('noopener noreferrer');
        expect(renewingNotes()).toEqual([]);
    });

    it('links an App Store subscription to Apple', () => {
        renderPage({
            plan: 'weekly',
            storePurchase: {
                ...playMonthly,
                store: 'app_store',
                plan: 'weekly',
                manageUrl: 'https://apps.apple.com/account/subscriptions',
            },
        });

        expect(manageLinks()[0].textContent).toContain(
            'Manage in the App Store',
        );
        expect(manageLinks()[0].href).toBe(
            'https://apps.apple.com/account/subscriptions',
        );
    });

    it('shows when a store lifetime was bought only when the store says, with nothing to manage', () => {
        const lifetime: StorePurchase = {
            ...playMonthly,
            store: 'app_store',
            plan: 'lifetime',
            expiresAt: null,
            purchasedAt: '2026-11-20T10:00:00+00:00',
            manageUrl: null,
        };
        renderPage({ plan: 'lifetime', storePurchase: lifetime });

        expect(currentPlan()).toContain(
            'Bought in the App Store on November 20, 2026. Sync is included for good.',
        );
        expect(manageLinks()).toHaveLength(0);

        cleanup();
        renderPage({
            plan: 'lifetime',
            storePurchase: { ...lifetime, purchasedAt: null },
        });

        expect(currentPlan()).toContain(
            'Bought in the App Store. Sync is included for good.',
        );
    });

    it('points out a store subscription still renewing next to a web lifetime', () => {
        renderPage({
            plan: 'lifetime',
            lifetimeSince: '2026-11-01T10:00:00+00:00',
            hasStripeCustomer: true,
            renewingStoreSubscriptions: [playMonthly],
        });

        expect(currentPlan()).toContain('Yours since November 1, 2026');
        expect(renewingNotes()).toEqual([
            'Your Monthly subscription in Google Play also renews on January 15, 2027. Cancel it there to stop paying for it.',
        ]);
        expect(manageLinks().map((link) => link.href)).toEqual([
            playMonthly.manageUrl,
        ]);
        expect(screen.queryByRole('link', { name: 'Invoices' })).not.toBeNull();
    });

    it('points out each renewing store subscription with its own link, a failing one included', () => {
        renderPage({
            plan: 'lifetime',
            renewingStoreSubscriptions: [
                {
                    ...playMonthly,
                    store: 'app_store',
                    manageUrl: 'https://apps.apple.com/account/subscriptions',
                },
                { ...playMonthly, plan: 'weekly', state: 'grace_period' },
            ],
        });

        expect(renewingNotes()).toEqual([
            'Your Monthly subscription in the App Store also renews on January 15, 2027. Cancel it there to stop paying for it.',
            'A payment of your Weekly subscription in Google Play failed and is being retried. Cancel it there if you no longer need it.',
        ]);
        expect(manageLinks().map((link) => link.href)).toEqual([
            'https://apps.apple.com/account/subscriptions',
            playMonthly.manageUrl,
        ]);
    });

    it('shows a link when a store subscription renews next to a store lifetime', () => {
        renderPage({
            plan: 'lifetime',
            storePurchase: {
                ...playMonthly,
                store: 'app_store',
                plan: 'lifetime',
                expiresAt: null,
                manageUrl: null,
            },
            renewingStoreSubscriptions: [playMonthly],
        });

        expect(renewingNotes()[0]).toContain('Google Play');
        expect(manageLinks()).toHaveLength(1);
    });

    it('leaves a Stripe subscriber without store links', () => {
        renderPage({
            plan: 'weekly',
            hasStripeCustomer: true,
            subscription: {
                paymentFailed: false,
                cancelled: false,
                endsAt: null,
                renewsAt: '2026-12-09T10:00:00+00:00',
            },
        });

        expect(currentPlan()).toContain('Renews on December 9, 2026.');
        expect(manageLinks()).toHaveLength(0);
        expect(
            screen.queryByRole('link', { name: 'Manage subscription' }),
        ).not.toBeNull();
    });
});
