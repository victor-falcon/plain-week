import { Toaster } from '@/components/ui/sonner';
import { useFlashToast } from '@/hooks/use-flash-toast';
import { useMediaQuery } from '@/hooks/use-media-query';
import { COMPACT_PLANNER_QUERY } from '@/lib/platform';

/** Toasts clear the home indicator and the browser's bottom bar. */
const SAFE_BOTTOM = {
    bottom: 'calc(16px + env(safe-area-inset-bottom))',
};

export function AppToaster() {
    useFlashToast();
    // The planner's phone and tablet layout (below `lg`): toasts sit at the
    // bottom center, where the thumb and the platform's own notices are.
    const compact = useMediaQuery(COMPACT_PLANNER_QUERY);

    // A modal dialog turns off pointer events on the page; toasts keep them,
    // so an "Undo" stays clickable while the task dialog is open.
    return (
        <Toaster
            position={compact ? 'bottom-center' : 'bottom-right'}
            mobileOffset={SAFE_BOTTOM}
            offset={compact ? SAFE_BOTTOM : undefined}
            toastOptions={{ className: 'pointer-events-auto' }}
        />
    );
}
