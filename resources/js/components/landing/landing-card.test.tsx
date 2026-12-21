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

const prices: Offers = {
    weekly: { price: '€2.99' },
    monthly: { price: '€7.99' },
    lifetime: { price: '€49.99', regularPrice: null, discountPercent: null },
    featured: null,
    soldOut: null,
};

const monthlyCode: Offers = {
    ...prices,
    featured: {
        code: 'EARLY50',
        plan: 'monthly',
        price: '€3.99',
        free: false,
        percentOff: 50,
    },
};

function planCards(): HTMLElement[] {
    return [
        ...document.querySelectorAll<HTMLElement>(
            '[data-test^="landing-plan-"]',
        ),
    ];
}

function monthlyCard() {
    return within(
        document.querySelector<HTMLElement>(
            '[data-test="landing-plan-monthly"]',
        )!,
    );
}

afterEach(() => {
    sessionStorage.clear();
    cleanup();
    offers = null;
    mcpEnabled = true;
    canRegister = true;
});

describe('LandingCard pricing', () => {
    it('recommends Monthly, with Weekly next to it and no Lifetime', () => {
        offers = prices;

        render(<LandingCard />);

        expect(planCards().map((card) => card.dataset.test)).toEqual([
            'landing-plan-monthly',
            'landing-plan-weekly',
        ]);

        const [monthly, weekly] = planCards();

        expect(monthly.classList.contains('border-foreground')).toBe(true);
        expect(monthlyCard().queryByText('Save 38 %')).not.toBeNull();
        expect(monthlyCard().queryByText('€7.99')).not.toBeNull();
        expect(monthlyCard().queryByText('/ month')).not.toBeNull();
        expect(weekly.classList.contains('border-foreground')).toBe(false);
        expect(within(weekly).queryByText('€2.99')).not.toBeNull();
        expect(screen.queryByText(/Lifetime|€49.99/)).toBeNull();
        expect(screen.queryByRole('link', { name: /lifetime/i })).toBeNull();
        expect(
            document.querySelector('[data-test="landing-free-tier"]')
                ?.textContent,
        ).toBe(
            'Free with an account: 5 new tasks a week. Demo without an account.',
        );
    });

    it('leads each plan to sign-up, remembering it', async () => {
        const user = userEvent.setup();

        offers = prices;

        render(<LandingCard />);

        const choose = screen.getByRole('link', { name: 'Choose monthly' });

        expect(choose.getAttribute('href')).toBe('/register');
        expect(
            screen
                .getByRole('link', { name: 'Choose weekly' })
                .getAttribute('href'),
        ).toBe('/register');

        await user.click(choose);

        expect(sessionStorage.getItem('plain-week.chosen-plan')).toBe(
            'monthly',
        );
    });

    it('shows the plans without sign-up buttons while sign-up is closed', () => {
        offers = prices;
        canRegister = false;

        render(<LandingCard />);

        expect(monthlyCard().queryByText('€7.99')).not.toBeNull();
        expect(
            screen.queryByRole('link', { name: 'Choose monthly' }),
        ).toBeNull();
        expect(
            screen.queryByRole('link', { name: 'Choose weekly' }),
        ).toBeNull();
    });

    it('keeps a place for Monthly while the prices load', () => {
        offers = null;

        render(<LandingCard />);

        expect(planCards().map((card) => card.dataset.test)).toEqual([
            'landing-plan-monthly',
            'landing-plan-weekly',
        ]);
    });

    it('recommends Weekly on its own row until Monthly has a price', () => {
        offers = { ...prices, monthly: null };

        render(<LandingCard />);

        expect(planCards().map((card) => card.dataset.test)).toEqual([
            'landing-plan-weekly',
        ]);

        const [weekly] = planCards();

        expect(weekly.classList.contains('border-foreground')).toBe(true);
        expect(weekly.classList.contains('sm:col-span-2')).toBe(true);
    });

    it('shows a featured code on its plan, the price without it struck through', () => {
        offers = monthlyCode;

        render(<LandingCard />);

        expect(monthlyCard().queryByText('€3.99')).not.toBeNull();
        expect(monthlyCard().queryByText('€7.99')).not.toBeNull();
        expect(
            document.querySelector('[data-test="featured-code-line"]')
                ?.textContent,
        ).toBe('€3.99 with code EARLY50');
    });

    it('leaves out a featured code for Lifetime, and any sold-out code', () => {
        offers = {
            ...prices,
            featured: {
                code: 'FOUNDER20',
                plan: 'lifetime',
                price: '€0',
                free: true,
            },
            soldOut: { code: 'FOUNDER10' },
        };

        render(<LandingCard />);

        expect(screen.queryByText(/FOUNDER/)).toBeNull();
        expect(screen.queryByText(/Founder|Launch|Sold out/)).toBeNull();
    });

    it('also without a featured code in prices cached before it existed', () => {
        offers = {
            weekly: prices.weekly,
            lifetime: prices.lifetime,
        };

        render(<LandingCard />);

        expect(
            document.querySelector('[data-test="featured-code-line"]'),
        ).toBeNull();
        expect(
            document.querySelector('[data-test="landing-plan-monthly"]'),
        ).toBeNull();
    });

    it('copies the code', async () => {
        const user = userEvent.setup();
        const writeText = vi
            .spyOn(navigator.clipboard, 'writeText')
            .mockResolvedValue();
        offers = monthlyCode;

        render(<LandingCard />);

        await user.click(
            screen.getByRole('button', { name: 'Copy the code EARLY50' }),
        );

        expect(writeText).toHaveBeenCalledWith('EARLY50');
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

describe('LandingCard mobile apps', () => {
    it('links to the App Store and shows Google Play as coming soon', () => {
        render(<LandingCard />);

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
});
