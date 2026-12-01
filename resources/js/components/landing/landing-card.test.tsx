// @vitest-environment happy-dom
import { cleanup, render, screen, within } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import type { Offers } from '@/components/billing/offers';
import { LandingCard } from './landing-card';

let offers: Offers | null | 'unavailable' = null;
let mcpEnabled = true;
let canRegister = true;

vi.mock('@/hooks/use-plan-prices', () => ({
    usePlanPrices: () => offers,
}));

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({
        props: { mcp: { enabled: mcpEnabled }, canRegister },
    }),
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
}));

const launchOffers: Offers = {
    weekly: { price: '€2.99' },
    lifetime: { price: '€16', regularPrice: '€64', discountPercent: 75 },
    featured: null,
};

const founderOffers: Offers = {
    ...launchOffers,
    featured: { code: 'FOUNDER20', plan: 'lifetime', price: '€0', free: true },
};

// The launch coupon is gone: the 75% only comes from the featured code.
const earlyOffers: Offers = {
    weekly: { price: '€2.99' },
    lifetime: { price: '€64', regularPrice: null, discountPercent: null },
    featured: {
        code: 'EARLY75',
        plan: 'lifetime',
        price: '€16',
        free: false,
        percentOff: 75,
    },
    soldOut: { code: 'FOUNDER20' },
};

function lifetimeCard() {
    return within(
        document.querySelector<HTMLElement>(
            '[data-test="landing-plan-lifetime"]',
        )!,
    );
}

afterEach(() => {
    cleanup();
    offers = null;
    mcpEnabled = true;
    canRegister = true;
});

describe('LandingCard pricing', () => {
    it('leads each plan to sign-up', () => {
        offers = launchOffers;

        render(<LandingCard />);

        expect(
            screen
                .getByRole('link', { name: 'Get lifetime' })
                .getAttribute('href'),
        ).toBe('/register');
    });

    it('shows the plans without sign-up buttons while sign-up is closed', () => {
        offers = launchOffers;
        canRegister = false;

        render(<LandingCard />);

        expect(lifetimeCard().queryByText('€16')).not.toBeNull();
        expect(screen.queryByRole('link', { name: 'Get lifetime' })).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'Choose weekly' }),
        ).toBeNull();
    });

    it('shows the launch price without a featured code', () => {
        offers = launchOffers;

        render(<LandingCard />);

        expect(lifetimeCard().queryByText('€16')).not.toBeNull();
        expect(lifetimeCard().queryByText('Launch −75%')).not.toBeNull();
        expect(
            document.querySelector('[data-test="featured-code-line"]'),
        ).toBeNull();
    });

    it('recommends Monthly first, then Weekly, with Lifetime quieter on its own row', () => {
        offers = {
            weekly: { price: '€2.99' },
            monthly: { price: '€7.99' },
            lifetime: {
                price: '€49.99',
                regularPrice: null,
                discountPercent: null,
            },
            featured: null,
            soldOut: null,
        };

        render(<LandingCard />);

        const cards = [
            ...document.querySelectorAll<HTMLElement>(
                '[data-test^="landing-plan-"]',
            ),
        ];

        expect(cards.map((card) => card.dataset.test)).toEqual([
            'landing-plan-monthly',
            'landing-plan-weekly',
            'landing-plan-lifetime',
        ]);

        const [monthly, weekly, lifetime] = cards;

        expect(monthly.classList.contains('border-foreground')).toBe(true);
        expect(within(monthly).queryByText('Save 38 %')).not.toBeNull();
        expect(within(monthly).queryByText('€7.99')).not.toBeNull();
        expect(within(monthly).queryByText('/ month')).not.toBeNull();
        expect(weekly.classList.contains('border-foreground')).toBe(false);
        expect(lifetime.classList.contains('sm:col-span-2')).toBe(true);
        expect(lifetime.classList.contains('bg-muted/50')).toBe(true);
        expect(
            within(lifetime).queryByText('Pay once, sync forever.'),
        ).not.toBeNull();
        // No launch offer, founder code or sold-out code set: no badges for them.
        expect(within(lifetime).queryByText(/Launch|Founder/)).toBeNull();
        expect(
            document.querySelector('[data-test="sold-out-code"]'),
        ).toBeNull();
        expect(
            screen
                .getByRole('link', { name: 'Choose monthly' })
                .getAttribute('href'),
        ).toBe('/register');
        expect(
            document.querySelector('[data-test="landing-free-tier"]')
                ?.textContent,
        ).toBe(
            'Free with an account: 5 new tasks a week. Demo without an account.',
        );
    });

    it('keeps a place for Monthly while the prices load', () => {
        offers = null;

        render(<LandingCard />);

        const cards = [
            ...document.querySelectorAll<HTMLElement>(
                '[data-test^="landing-plan-"]',
            ),
        ].map((card) => card.dataset.test);

        expect(cards).toEqual([
            'landing-plan-monthly',
            'landing-plan-weekly',
            'landing-plan-lifetime',
        ]);
    });

    it('recommends Weekly on its own row until Monthly has a price', () => {
        offers = launchOffers;

        render(<LandingCard />);

        expect(
            document.querySelector('[data-test="landing-plan-monthly"]'),
        ).toBeNull();

        const weekly = document.querySelector<HTMLElement>(
            '[data-test="landing-plan-weekly"]',
        )!;

        expect(weekly.classList.contains('border-foreground')).toBe(true);
        expect(weekly.classList.contains('sm:col-span-2')).toBe(true);
    });

    it('also without a featured code in prices cached before it existed', () => {
        offers = {
            weekly: launchOffers.weekly,
            lifetime: launchOffers.lifetime,
        };

        render(<LandingCard />);

        expect(lifetimeCard().queryByText('€16')).not.toBeNull();
        expect(
            document.querySelector('[data-test="featured-code-line"]'),
        ).toBeNull();
    });

    it('shows lifetime free with the featured code, the regular price struck through', () => {
        offers = founderOffers;

        render(<LandingCard />);

        const card = lifetimeCard();

        expect(card.queryByText('€0')).not.toBeNull();
        expect(card.queryByText('€64')).not.toBeNull();
        expect(card.queryByText('Founder offer')).not.toBeNull();
        expect(card.queryByText('Launch −75%')).toBeNull();
        expect(
            card.queryByText('Free for our first founders, synced forever.'),
        ).not.toBeNull();
        expect(
            document.querySelector('[data-test="featured-code-line"]')
                ?.textContent,
        ).toBe('Use code FOUNDER20');
        // The weekly card is unchanged.
        expect(
            document.querySelector('[data-test="landing-plan-weekly"]')
                ?.textContent,
        ).toContain('€2.99/ week');
    });

    it('shows a launch code without the launch coupon, and the sold-out code', () => {
        offers = earlyOffers;

        render(<LandingCard />);

        const card = lifetimeCard();

        expect(card.queryByText('€16')).not.toBeNull();
        expect(card.queryByText('€64')).not.toBeNull();
        expect(card.queryByText('Launch −75%')).not.toBeNull();
        expect(card.queryByText('Pay once, sync forever.')).not.toBeNull();
        expect(
            document.querySelector('[data-test="featured-code-line"]')
                ?.textContent,
        ).toBe('€16 with code EARLY75');

        const soldOut = document.querySelector<HTMLElement>(
            '[data-test="sold-out-code"]',
        )!;

        expect(soldOut.textContent).toBe(
            'FOUNDER20Sold outFree for our first founders.',
        );
        // Plain text: it cannot be copied or used.
        expect(within(soldOut).queryByRole('button')).toBeNull();
        expect(card.queryByRole('button', { name: /FOUNDER20/ })).toBeNull();
    });

    it('says "Launch offer" for an amount-off launch code', () => {
        offers = {
            ...earlyOffers,
            featured: { ...earlyOffers.featured!, percentOff: null },
        };

        render(<LandingCard />);

        expect(lifetimeCard().queryByText('Launch offer')).not.toBeNull();
    });

    it('has no sold-out line without a sold-out code', () => {
        offers = { ...earlyOffers, soldOut: null };

        render(<LandingCard />);

        expect(
            document.querySelector('[data-test="sold-out-code"]'),
        ).toBeNull();
    });

    it('copies the code', async () => {
        const user = userEvent.setup();
        const writeText = vi
            .spyOn(navigator.clipboard, 'writeText')
            .mockResolvedValue();
        offers = founderOffers;

        render(<LandingCard />);

        await user.click(
            screen.getByRole('button', { name: 'Copy the code FOUNDER20' }),
        );

        expect(writeText).toHaveBeenCalledWith('FOUNDER20');
        expect((await screen.findByRole('status')).textContent).toBe(
            'Code copied',
        );
    });
});

describe('LandingCard AI agents', () => {
    const block = () =>
        document.querySelector<HTMLElement>('[data-test="landing-agents"]');

    it('announces the MCP connector with example requests and the plan it needs', () => {
        render(<LandingCard />);

        const agents = within(block()!);

        expect(
            agents.getByRole('heading', {
                name: 'Your AI agent can plan your week',
            }),
        ).not.toBeNull();
        expect(agents.queryByText('New')).not.toBeNull();
        expect(
            agents.getAllByRole('listitem').map((item) => item.textContent),
        ).toEqual([
            '“Move everything unfinished to Friday.”',
            '“Plan next week from these notes.”',
            "“What's left for today?”",
        ]);
        expect(agents.queryByText(/Comes with a paid plan/)).not.toBeNull();
        expect(agents.queryAllByRole('link')).toHaveLength(0);
        expect(agents.queryAllByRole('img')).toHaveLength(0);
    });

    it('comes right after the product shots', () => {
        render(<LandingCard />);

        const shots = screen.getByRole('figure', {
            name: 'The planner on a desktop and on a phone',
        });

        expect(shots.nextElementSibling).toBe(block());
    });

    it('answers whether it works with Claude or ChatGPT', async () => {
        const user = userEvent.setup();

        render(<LandingCard />);
        await user.click(
            screen.getByRole('button', {
                name: 'Can I use it with Claude or ChatGPT?',
            }),
        );

        expect(screen.queryByText(/Settings › Agents & apps/)).not.toBeNull();
    });

    it('leaves the block and its question out when the MCP server is off', () => {
        mcpEnabled = false;
        render(<LandingCard />);

        expect(block()).toBeNull();
        expect(
            screen.queryByRole('button', {
                name: 'Can I use it with Claude or ChatGPT?',
            }),
        ).toBeNull();
    });
});
