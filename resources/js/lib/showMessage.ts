import { toast } from 'vue-sonner';
import type { FlashToast } from '@/types/ui';

const TIME_TO_READ_MS = 10_000;

/**
 * Shows a short message at the top of the page. "Saved" needs only a glance and goes away after a few seconds;
 * anything else tells the person what went wrong or what to do, so it stays long enough to read and can be closed.
 */
export function showMessage({ type, message }: FlashToast): void {
    toast[type](
        message,
        type === 'success'
            ? undefined
            : { duration: TIME_TO_READ_MS, closeButton: true },
    );
}
