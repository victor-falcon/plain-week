import { readStorage, writeStorage } from '@/lib/storage';

/** Set once the prompt was answered on this device ("Remind me", "Not now"). */
export const PUSH_PROMPT_KEY = 'plain-week.push-prompt-answered';

const listeners = new Set<() => void>();

/** The text of the timed task that asked for the prompt, null while none did. */
let pending: string | null = null;

function notify() {
    listeners.forEach((listener) => listener());
}

/**
 * The contextual notifications prompt ("Remind you before «task»?"), an
 * external store for `useSyncExternalStore`. Saving a task with a time calls
 * `offer`; the planner's `PushPrompt` then checks whether this browser can
 * still be asked (signed in, Web Push on the instance, not subscribed, not
 * blocked) and drops the offer when it cannot. Answering it marks this
 * device, so it is asked at most once per device.
 */
export const pushPromptStore = {
    subscribe: (listener: () => void) => {
        listeners.add(listener);

        return () => {
            listeners.delete(listener);
        };
    },
    pending: () => pending,
    /** A task was saved with a time: ask about it, unless this device answered already. */
    offer: (taskText: string) => {
        if (
            pending !== null ||
            readStorage('local', PUSH_PROMPT_KEY) !== null
        ) {
            return;
        }

        pending = taskText;
        notify();
    },
    /** This browser cannot be asked now: forget the offer, ask on a later task. */
    drop: () => {
        pending = null;
        notify();
    },
    /** Answered: never asked again on this device. */
    answer: () => {
        writeStorage('local', PUSH_PROMPT_KEY, '1');
        pending = null;
        notify();
    },
};
