import { router } from '@inertiajs/vue3';
import { ref } from 'vue';
import type { Ref } from 'vue';
import UpdateTableColumnsController from '@/actions/App/Http/Controllers/Settings/UpdateTableColumnsController';

export type UseColumnSettingsReturn = {
    hiddenColumns: Ref<string[]>;
    toggle: (columnKey: string) => void;
};

/**
 * The person's choice of columns for one table, saved per account so it follows them to every device.
 * Every tick is saved at once (a later navigation must not lose it); the save is quiet: it keeps the
 * page's state and scroll position and asks only for the `hiddenColumns` prop, so a page whose list is
 * a lazy prop doesn't query it again. A refused save puts the checkbox back.
 */
export function useColumnSettings(
    tableKey: string,
    initialHidden: string[],
): UseColumnSettingsReturn {
    const hiddenColumns = ref<string[]>([...initialHidden]);

    function save(previous: string[]): void {
        router.put(
            UpdateTableColumnsController.url({ tableKey }),
            { hidden_columns: hiddenColumns.value },
            {
                preserveState: true,
                preserveScroll: true,
                only: ['hiddenColumns'],
                onError: () => (hiddenColumns.value = previous),
            },
        );
    }

    function toggle(columnKey: string): void {
        const previous = hiddenColumns.value;
        hiddenColumns.value = previous.includes(columnKey)
            ? previous.filter((key) => key !== columnKey)
            : [...previous, columnKey];

        save(previous);
    }

    return { hiddenColumns, toggle };
}
