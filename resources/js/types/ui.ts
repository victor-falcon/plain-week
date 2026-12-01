import type { Plan } from '@/types/auth';

export type FlashToast = {
    type: 'success' | 'info' | 'warning' | 'error';
    message: string;
};

/** The celebration after a payment, flashed by `BillingController::celebrate`. */
export type Celebration = {
    /** Null only if the plan could not be told yet. */
    plan: Plan | null;
};
