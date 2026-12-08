import { useCallback, useSyncExternalStore } from 'react';

/** Whether `query` matches now; follows changes. `false` without a window. */
export function useMediaQuery(query: string): boolean {
    const subscribe = useCallback(
        (onChange: () => void) => {
            if (typeof window.matchMedia !== 'function') {
                return () => {};
            }

            const mql = window.matchMedia(query);
            mql.addEventListener('change', onChange);

            return () => mql.removeEventListener('change', onChange);
        },
        [query],
    );

    return useSyncExternalStore(
        subscribe,
        () =>
            typeof window.matchMedia === 'function' &&
            window.matchMedia(query).matches,
        () => false,
    );
}
