import { router } from '@inertiajs/vue3';
import { showMessage } from '@/lib/showMessage';
import type { FlashToast } from '@/types/ui';

export function initializeFlashToast(): void {
    const shown = new Set<string>();

    router.on('flash', (event) => {
        const flash = (event as CustomEvent).detail?.flash;
        const data = flash?.toast as FlashToast | undefined;

        if (!data || (data.id && shown.has(data.id))) {
            return;
        }

        if (data.id) {
            shown.add(data.id);
        }

        showMessage(data);
    });
}
