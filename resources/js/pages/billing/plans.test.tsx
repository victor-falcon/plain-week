// @vitest-environment happy-dom
import { cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Offers } from '@/components/billing/offers';
import Plans from './plans';

const start = vi.fn();
const replaceProp = vi.fn();

type HttpOptions = {
    onSuccess?: (response: unknown) => void;
};

/** What the promotion-code endpoint answers, per test. */
let answerCode: (
    url: string,
    code: string,
    options: HttpOptions,
    setError: (message: string) => void,
) => void = () => {};

vi.mock('@inertiajs/react', async () => {
    const { useState } = await import('react');

    return {
        Head: () => null,
        router: { replaceProp: (...args: unknown[]) => replaceProp(...args) },
        // A minimal stand-in for Inertia's `useHttp` (it posts with XHR).
        useHttp: <T extends Record<string, string>>(initial: T) => {
            const [data, setData] = useState(initial);
            const [errors, setErrors] = useState<Record<string, string>>({});

            return {
                data,
                errors,
                processing: false,
                setData: (key: string, value: string) =>
                    setData((current) => ({ ...current, [key]: value })),
                clearErrors: () => setErrors({}),
                cancel: () => {},
                setError: (key: string, value: string) =>
                    setErrors((current) => ({ ...current, [key]: value })),
                post: (url: string, options: HttpOptions) => {
                    answerCode(url, data.code, options, (message) =>
                        setErrors({ code: message }),
                    );

                    return Promise.resolve();
                },
            };
        },
        Link: ({
            children,
            href,
            ...props
        }: {
            children: React.ReactNode;
            href: string | { url: string };
        }) => (
            <a href={typeof href === 'string' ? href : href.url} {...props}>
                {children}
            </a>
        ),
        usePage: () => ({ props: { auth: { user: { id: 7 } } } }),
        usePoll: () => ({ stop: vi.fn() }),
    };
});

const logOut = vi.fn();

vi.mock('@/hooks/use-logout', () => ({
    useLogout: () => logOut,
}));

let savedTasks: number | undefined = 3;

vi.mock('@/hooks/use-saved-task-count', () => ({
    useSavedTaskCount: () => savedTasks,
}));

vi.mock('@/hooks/use-checkout', () => ({
    useCheckout: () => ({ start, pending: null }),
}));

const send = vi.fn(() => Promise.resolve(new Response(null)));

vi.mock('@/lib/sync/transport', () => ({
    send: (...args: unknown[]) => send(...(args as [])),
}));

const offers: Offers = {
    weekly: { price: '€2.99' },
    monthly: { price: '€7.99' },
    lifetime: { price: '€49.99', regularPrice: null, discountPercent: null },
    featured: null,
    soldOut: null,
};

const founderOffers: Offers = {
    ...offers,
    featured: { code: 'FOUNDER20', plan: 'monthly', price: '€0', free: true },
};

const checkoutButton = () =>
    document.querySelector<HTMLElement>('[data-test="checkout-button"]')!;
const renewalNote = () =>
    document.querySelector('[data-test="renewal-note"]')?.textContent;
const checked = (name: RegExp) =>
    screen.getByRole('radio', { name }).getAttribute('aria-checked');

afterEach(() => {
    cleanup();
    start.mockClear();
    logOut.mockClear();
    send.mockClear();
    replaceProp.mockClear();
    savedTasks = 3;
    sessionStorage.clear();
});

describe('Plans', () => {
    it('reads like the apps: the saved tasks, Monthly first and preselected, then Weekly', () => {
        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        expect(
            screen.getByRole('dialog', { name: 'Your week, without limits' }),
        ).not.toBeNull();
        expect(
            screen.queryByText(
                'Your 3 tasks are already saved. Choose how to continue.',
            ),
        ).not.toBeNull();
        expect(screen.getAllByRole('radio').map((radio) => radio.id)).toEqual([
            'plan-monthly',
            'plan-weekly',
        ]);
        expect(checked(/Monthly/)).toBe('true');
        expect(screen.queryByText('Save 38 %')).not.toBeNull();
        expect(screen.queryByRole('radio', { name: /Lifetime/ })).toBeNull();
        expect(
            screen.getAllByRole('listitem').map((item) => item.textContent),
        ).toEqual([
            'Unlimited tasks',
            'Sync between your devices',
            'Google Calendar, AI agents and apps',
        ]);
        expect(checkoutButton().textContent).toBe(
            'Subscribe for €7.99 a month',
        );
        expect(renewalNote()).toBe(
            'Renews every month until you cancel it in Settings › Billing.',
        );
        expect(screen.queryByText(/Step 2 of 2/)).toBeNull();
        expect(screen.queryByText(/Not now/)).toBeNull();
        expect(
            screen.getByRole('link', { name: 'Terms of Service' }),
        ).not.toBeNull();
    });

    it('says one task, or none, without a count', () => {
        savedTasks = 1;
        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);
        expect(
            screen.queryByText(
                'Your task is already saved. Choose how to continue.',
            ),
        ).not.toBeNull();
        cleanup();

        savedTasks = 0;
        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);
        expect(screen.queryByText('Choose how to continue.')).not.toBeNull();
    });

    it('leaves the description out while the local count loads', () => {
        savedTasks = undefined;
        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        expect(screen.queryByText(/Choose how to continue/)).toBeNull();
    });

    it('continues free to the planner', () => {
        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        const continueFree = screen.getByRole('link', {
            name: 'Continue free 5 tasks a week',
        });

        expect(continueFree.getAttribute('href')).toBe('/');
    });

    it('opens the one-time Lifetime offer on the first "Continue free" and marks it seen', async () => {
        const user = userEvent.setup();

        render(
            <Plans
                plans={offers}
                processing={false}
                lifetimeOfferSeen={false}
            />,
        );

        expect(send).not.toHaveBeenCalled();

        await user.click(
            screen.getByRole('link', { name: 'Continue free 5 tasks a week' }),
        );

        expect(
            screen.getByRole('dialog', {
                name: 'Pay once and forget about it',
            }),
        ).not.toBeNull();
        expect(
            screen.getByText(/Before you continue free: Lifetime/),
        ).not.toBeNull();
        expect(
            document.querySelector('[data-test="lifetime-offer-price"]')
                ?.textContent,
        ).toBe('€49.99once');
        expect(send).toHaveBeenCalledWith('/billing/lifetime-offer/seen', {
            method: 'POST',
        });
        expect(replaceProp).toHaveBeenCalledWith('lifetimeOfferSeen', true);

        expect(
            screen
                .getByRole('link', { name: 'Continue free' })
                .getAttribute('href'),
        ).toBe('/');

        await user.click(
            screen.getByRole('button', { name: 'Buy for €49.99' }),
        );

        expect(start).toHaveBeenCalledWith('lifetime');
    });

    it('goes straight to the planner once the offer was seen', async () => {
        const user = userEvent.setup();

        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        await user.click(
            screen.getByRole('link', { name: 'Continue free 5 tasks a week' }),
        );

        expect(screen.queryByText('Pay once and forget about it')).toBeNull();
        expect(send).not.toHaveBeenCalled();
    });

    it('starts checkout for the chosen plan', async () => {
        const user = userEvent.setup();

        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        await user.click(screen.getByRole('radio', { name: /Weekly/ }));

        expect(renewalNote()).toBe(
            'Renews every week until you cancel it in Settings › Billing.',
        );

        await user.click(
            screen.getByRole('button', {
                name: 'Subscribe for €2.99 a week',
            }),
        );

        expect(start).toHaveBeenCalledWith('weekly', {
            code: undefined,
            onError: expect.any(Function),
        });
    });

    it('preselects Weekly until Monthly has a price', () => {
        render(
            <Plans
                plans={{ ...offers, monthly: null }}
                processing={false}
                lifetimeOfferSeen
            />,
        );

        expect(screen.queryByRole('radio', { name: /Monthly/ })).toBeNull();
        expect(checked(/Weekly/)).toBe('true');
        expect(checkoutButton().textContent).toBe('Subscribe for €2.99 a week');
    });

    it('preselects the plan picked on the landing card, once', () => {
        sessionStorage.setItem('plain-week.chosen-plan', 'weekly');

        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        expect(checked(/Weekly/)).toBe('true');
        expect(sessionStorage.getItem('plain-week.chosen-plan')).toBeNull();
    });

    it('ignores a Lifetime picked on an older landing card', () => {
        sessionStorage.setItem('plain-week.chosen-plan', 'lifetime');

        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        expect(screen.queryByRole('radio', { name: /Lifetime/ })).toBeNull();
        expect(checked(/Monthly/)).toBe('true');
    });

    it('falls back to Weekly when Monthly, picked on the landing card, has no price', () => {
        sessionStorage.setItem('plain-week.chosen-plan', 'monthly');

        render(
            <Plans
                plans={{ ...offers, monthly: null }}
                processing={false}
                lifetimeOfferSeen
            />,
        );

        expect(checked(/Weekly/)).toBe('true');
    });

    it('applies a promotion code to the chosen plan and sends it to checkout', async () => {
        const user = userEvent.setup();

        answerCode = (url, code, options, setError) => {
            if (url.endsWith('/monthly') && code === 'pwfriends26') {
                options.onSuccess?.({
                    code: 'PWFRIENDS26',
                    price: '€3.99',
                    free: false,
                });
            } else {
                setError("This code isn't valid for this plan.");
            }
        };

        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        await user.click(screen.getByRole('button', { name: 'Have a code?' }));
        await user.type(
            screen.getByRole('textbox', { name: 'Promotion code' }),
            'pwfriends26',
        );
        await user.click(screen.getByRole('button', { name: 'Apply' }));

        expect(
            screen.queryByText('PWFRIENDS26 applied: €3.99 today.'),
        ).not.toBeNull();
        expect(checkoutButton().textContent).toBe(
            'Subscribe for €3.99 a month',
        );

        // The code is for Monthly only: Weekly checks it again and refuses it.
        await user.click(screen.getByRole('radio', { name: /Weekly/ }));

        expect(
            screen.queryByText("This code isn't valid for this plan."),
        ).not.toBeNull();
        expect(checkoutButton().textContent).toBe('Subscribe for €2.99 a week');

        await user.click(screen.getByRole('radio', { name: /Monthly/ }));
        await user.click(checkoutButton());

        expect(start).toHaveBeenCalledWith(
            'monthly',
            expect.objectContaining({ code: 'pwfriends26' }),
        );
    });

    it('prefills the featured code on its plan, and drops it on the other one', async () => {
        const user = userEvent.setup();
        const checkedCodes: string[] = [];

        answerCode = (url, code, options, setError) => {
            checkedCodes.push(`${url.split('/').pop()}:${code}`);

            if (url.endsWith('/monthly') && code === 'FOUNDER20') {
                options.onSuccess?.({
                    code: 'FOUNDER20',
                    price: '€0',
                    free: true,
                });
            } else {
                setError("This code isn't valid for this plan.");
            }
        };

        render(
            <Plans
                plans={founderOffers}
                processing={false}
                lifetimeOfferSeen
            />,
        );

        expect(
            await screen.findByText('FOUNDER20 applied: €0 today.'),
        ).not.toBeNull();
        // Nothing to pay: no price in the button.
        expect(checkoutButton().textContent).toBe('Continue');
        expect(renewalNote()).toBe(
            'Nothing to pay and no card needed. Stripe confirms the order.',
        );

        await user.click(screen.getByRole('radio', { name: /Weekly/ }));

        expect(
            screen.queryByRole('textbox', { name: 'Promotion code' }),
        ).toBeNull();
        expect(screen.queryByText(/isn't valid/)).toBeNull();
        expect(checkedCodes).toEqual(['monthly:FOUNDER20']);
    });

    it('keeps a way to log out', async () => {
        const user = userEvent.setup();

        render(<Plans plans={offers} processing={false} lifetimeOfferSeen />);

        await user.click(screen.getByRole('button', { name: 'Log out' }));

        expect(logOut).toHaveBeenCalledOnce();
    });
});
