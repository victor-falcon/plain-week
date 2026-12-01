// @vitest-environment happy-dom
import { act, cleanup, render, screen } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import { limitSheetStore } from '@/lib/billing/free-limit';
import { LimitSheet } from './limit-sheet';

const start = vi.fn();

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: { auth: { user: { created_at: new Date().toISOString() } } },
    }),
}));

vi.mock('@/hooks/use-plan-prices', () => ({
    usePlanPrices: () => ({
        weekly: { price: '2,99 €' },
        monthly: { price: '7,99 €' },
        lifetime: {
            price: '49,99 €',
            regularPrice: null,
            discountPercent: null,
        },
    }),
}));

vi.mock('@/hooks/use-checkout', () => ({
    useCheckout: () => ({ start, pending: null }),
}));

afterEach(() => {
    act(() => limitSheetStore.close());
    cleanup();
    start.mockClear();
});

function open(text: string | null = 'Buy tickets') {
    render(<LimitSheet />);
    act(() =>
        limitSheetStore.open({
            kept: text === null ? null : { text, how: 'draft' },
            summary: {
                weeklyLimit: 5,
                createdThisWeek: 5,
                resetsAt: '2026-12-07T00:00:00Z',
            },
        }),
    );
}

describe('LimitSheet', () => {
    it('says the task was kept as a draft and when the limit comes back', () => {
        open();

        expect(
            screen.getByRole('heading', {
                name: "You've reached 5 tasks this week",
            }),
        ).not.toBeNull();
        expect(
            screen.getByText(/We saved «Buy tickets» as a draft/),
        ).not.toBeNull();
    });

    it('preselects Monthly with its saving and checks out the chosen plan', async () => {
        const browser = userEvent.setup();

        open();

        expect(
            screen.getByRole('radio', { name: /Monthly/ }).dataset.state,
        ).toBe('checked');
        expect(screen.getByText('Save 38 %')).not.toBeNull();

        await browser.click(
            screen.getByRole('button', {
                name: 'Subscribe for 7,99 € a month',
            }),
        );

        expect(start).toHaveBeenCalledWith('monthly');

        await browser.click(screen.getByRole('radio', { name: /Lifetime/ }));
        await browser.click(
            screen.getByRole('button', { name: 'Buy for 49,99 €' }),
        );

        expect(start).toHaveBeenLastCalledWith('lifetime');
    });

    it('closes with "Not now" and keeps nothing open', async () => {
        const browser = userEvent.setup();

        open();
        await browser.click(screen.getByRole('button', { name: 'Not now' }));

        expect(limitSheetStore.get()).toBeNull();
    });
});
