// @vitest-environment happy-dom
import { cleanup, render, screen } from '@testing-library/react';
import { afterEach, describe, expect, it, vi } from 'vite-plus/test';
import SocialLoginButtons, { socialErrorMessage } from './social-login-buttons';

let socialLogin = { google: true, apple: true };

vi.mock('@inertiajs/react', () => ({
    usePage: () => ({ props: { socialLogin } }),
}));

describe('SocialLoginButtons', () => {
    afterEach(() => {
        cleanup();
        socialLogin = { google: true, apple: true };
    });

    it('renders nothing while both providers are off', () => {
        socialLogin = { google: false, apple: false };
        const { container } = render(<SocialLoginButtons />);

        expect(container.innerHTML).toBe('');
    });

    it('re-authenticates only with the linked providers', () => {
        render(<SocialLoginButtons confirm only={['apple']} />);

        expect(
            screen
                .getByRole('link', { name: 'Continue with Apple' })
                .getAttribute('href'),
        ).toBe('/auth/apple/redirect?confirm=1');
        expect(
            screen.queryByRole('link', { name: 'Continue with Google' }),
        ).toBeNull();
    });

    it('hides a linked provider that is off', () => {
        socialLogin = { google: false, apple: true };
        const { container } = render(
            <SocialLoginButtons confirm only={['google']} />,
        );

        expect(container.innerHTML).toBe('');
    });
});

describe('socialErrorMessage', () => {
    it('names the provider, and falls back to a generic message', () => {
        expect(
            socialErrorMessage({ provider: 'apple', reason: 'wrong_account' }),
        ).toBe(
            'You signed in to Apple with another account. Use the one linked to this account.',
        );
        expect(
            socialErrorMessage({ provider: 'google', reason: 'something_new' }),
        ).toBe('Signing in with Google did not work. Try again.');
        expect(socialErrorMessage(null)).toBeNull();
    });
});
