import { computed, ref } from 'vue';
import type { ComputedRef, Ref } from 'vue';
import type { UseListReloadReturn } from '@/composables/useListReload';
import type { TableSort } from '@/types';

export type UseServerSortReturn = {
    sort: Ref<TableSort>;
    /** True while a slow reload that a click on a heading started is still the newest one. */
    loading: ComputedRef<boolean>;
    setSort: (sort: TableSort) => void;
    /** The address parameters of the current order; empty while it is the default, like the other filters. */
    queryParams: () => { sort?: string; direction?: string };
};

/**
 * Sorting done by the server. The page passes its list reload (see useListReload), shared with its
 * filters; this keeps the chosen order and tells the heading when the new order is still on its way.
 */
export function useServerSort(
    initial: TableSort,
    defaultSort: TableSort,
    list: UseListReloadReturn,
): UseServerSortReturn {
    const sort = ref<TableSort>({ ...initial });
    const sortRequest = ref<number | null>(null);
    const loading = computed(
        () =>
            list.loading.value &&
            sortRequest.value === list.newestRequest.value,
    );

    function setSort(next: TableSort): void {
        const previous = sort.value;
        sort.value = { ...next };

        // When the newest request fails, or a visit to another page cancels it, the rows keep their old
        // order, so the heading goes back to showing that order.
        sortRequest.value = list.reload({
            onFailed: () => (sort.value = previous),
        });
    }

    function queryParams(): { sort?: string; direction?: string } {
        const isDefault =
            sort.value.column === defaultSort.column &&
            sort.value.direction === defaultSort.direction;

        return isDefault
            ? {}
            : { sort: sort.value.column, direction: sort.value.direction };
    }

    return { sort, loading, setSort, queryParams };
}
