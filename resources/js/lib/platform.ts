/**
 * What kind of device the app runs on, for the few places that follow the
 * platform's own look or behaviour (Web Push on iOS, the "Task added" notice:
 * iOS gets its own look, Android and anything else the Material one).
 */

/** iPhone, iPad or iPod; iPadOS reports itself as a Mac with touch. */
export function isIos(): boolean {
    return (
        /iPad|iPhone|iPod/.test(navigator.userAgent) ||
        (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1)
    );
}

/** The planner's phone and tablet layout: below Tailwind's `lg`. */
export const COMPACT_PLANNER_QUERY = '(max-width: 1023px)';

/**
 * That layout on a touch screen: typing there uses the on-screen keyboard.
 */
export const TOUCH_PLANNER_QUERY = `${COMPACT_PLANNER_QUERY} and (pointer: coarse)`;

/** Whether the planner shows its touch layout right now. */
export function isTouchPlanner(): boolean {
    return (
        typeof window.matchMedia === 'function' &&
        window.matchMedia(TOUCH_PLANNER_QUERY).matches
    );
}
