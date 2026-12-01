import { usePage } from '@inertiajs/react';
import { Bell } from 'lucide-react';
import { useEffect, useState, useSyncExternalStore } from 'react';
import { toast } from 'sonner';
import { FloatingCard } from '@/components/floating-card';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { t } from '@/lib/i18n';
import { deviceState, enable } from '@/lib/notifications/device';
import { pushPromptStore } from '@/lib/notifications/prompt';
import { cn } from '@/lib/utils';

const pill = 'h-12 rounded-full text-base font-semibold';

/**
 * Whether this browser can be asked: signed in (guests have no account to
 * notify), Web Push on this instance, push supported here (not an iOS tab
 * outside the Home Screen), never asked by the browser and not subscribed.
 * Resolves the task text that may be asked about, or null while checking or
 * when it cannot (the offer is then dropped).
 */
function useAskable(task: string | null): string | null {
    const { auth, notifications } = usePage().props;
    const signedIn = Boolean(auth.user);
    const vapidPublicKey = notifications?.enabled
        ? notifications.vapidPublicKey
        : null;
    const [askable, setAskable] = useState<string | null>(null);

    useEffect(() => {
        if (task === null) {
            return;
        }

        if (!signedIn || !vapidPublicKey) {
            pushPromptStore.drop();

            return;
        }

        let current = true;

        void deviceState().then((state) => {
            if (!current) {
                return;
            }

            if (
                state.support === 'supported' &&
                state.permission === 'default' &&
                !state.enabled
            ) {
                setAskable(task);
            } else {
                pushPromptStore.drop();
            }
        });

        return () => {
            current = false;
        };
    }, [task, signedIn, vapidPublicKey]);

    return task !== null && askable === task ? task : null;
}

/**
 * The contextual notifications prompt: the first time a signed-in user saves
 * a task with a time, "Remind you before «task»?". "Remind me" turns Web Push
 * on for this device (the Settings › Notifications flow: the browser asks for
 * the permission), "Not now" (or Esc) leaves it off; either answer is kept on
 * this device and it is never asked again here (unless the browser's own
 * permission question was dismissed unanswered: then a later timed task asks
 * again). Waits while the task dialog
 * is open (`waiting`), so it shows once the dialog closes.
 */
export function PushPrompt({ waiting }: { waiting: boolean }) {
    const task = useSyncExternalStore(
        pushPromptStore.subscribe,
        pushPromptStore.pending,
        () => null,
    );
    const askable = useAskable(task);
    const vapidPublicKey = usePage().props.notifications?.vapidPublicKey;
    const [busy, setBusy] = useState(false);

    if (askable === null || waiting || !vapidPublicKey) {
        return null;
    }

    const remind = () => {
        setBusy(true);

        enable(vapidPublicKey)
            .then((granted) => {
                if (granted) {
                    toast.success(t('settings.notifications.turnedOn'));
                } else if (Notification.permission === 'default') {
                    toast.info(t('settings.notifications.stayOff'));
                }
            })
            .catch(() => {
                toast.error(
                    navigator.onLine
                        ? t('settings.notifications.turnOnFailed')
                        : t('settings.notifications.offline'),
                );
            })
            .finally(() => {
                setBusy(false);

                // The browser's own question was dismissed unanswered: ask again on a later timed task.
                if (Notification.permission === 'default') {
                    pushPromptStore.drop();
                } else {
                    pushPromptStore.answer();
                }
            });
    };

    const dismiss = () => {
        if (!busy) {
            pushPromptStore.answer();
        }
    };

    return (
        <FloatingCard
            title={t('settings.notifications.promptTitle', { task: askable })}
            description={t('settings.notifications.promptDescription')}
            onClose={dismiss}
            hideCloseButton
            icon={
                <span
                    aria-hidden
                    className="flex size-12 items-center justify-center rounded-full bg-muted"
                >
                    <Bell className="size-6" />
                </span>
            }
            titleClassName="text-2xl"
            onOpenAutoFocus={(event) => {
                event.preventDefault();
                document.getElementById('push-prompt-accept')?.focus();
            }}
        >
            <div className="grid grid-cols-2 gap-3">
                <Button
                    variant="outline"
                    className={cn(
                        pill,
                        'border-2 border-foreground bg-background text-foreground hover:bg-muted dark:bg-background',
                    )}
                    onClick={dismiss}
                    disabled={busy}
                    data-test="push-prompt-dismiss"
                >
                    {t('settings.notifications.promptDismiss')}
                </Button>
                <Button
                    id="push-prompt-accept"
                    className={cn(
                        pill,
                        'bg-foreground text-background hover:bg-foreground/90',
                    )}
                    onClick={remind}
                    disabled={busy}
                    data-test="push-prompt-accept"
                >
                    {busy && <Spinner />}
                    {t('settings.notifications.promptAccept')}
                </Button>
            </div>
        </FloatingCard>
    );
}
