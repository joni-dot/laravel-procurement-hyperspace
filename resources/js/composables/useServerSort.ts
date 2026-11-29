import { ref } from 'vue';
import type { Ref } from 'vue';
import type { TableSort } from '@/types';

export type ReloadCallbacks = {
    onFinish: () => void;
    /** The request failed or was cancelled: the rows still have the old order. */
    onError: () => void;
    onCancel: () => void;
};

export type UseServerSortReturn = {
    sort: Ref<TableSort>;
    /** True from the click on a heading until the newly ordered rows have arrived. */
    loading: Ref<boolean>;
    setSort: (sort: TableSort) => void;
    /** The address parameters of the current order; empty while it is the default, like the other filters. */
    queryParams: () => { sort?: string; direction?: string };
};

/**
 * Sorting done by the server. The page passes its own reload (a partial `router.get` with its filters);
 * this keeps the chosen order and the loading state the table shows meanwhile.
 */
export function useServerSort(
    initial: TableSort,
    defaultSort: TableSort,
    reload: (callbacks: ReloadCallbacks) => void,
): UseServerSortReturn {
    const sort = ref<TableSort>({ ...initial });
    const loading = ref(false);
    let latestRequest = 0;

    function setSort(next: TableSort): void {
        const previous = sort.value;
        sort.value = { ...next };
        loading.value = true;
        // A click during a load starts a new request; only the newest one may end the loading state.
        const request = ++latestRequest;

        // When the newest request fails, or another visit cancels it, the rows keep their old order,
        // so the heading goes back to showing that order.
        const keepPreviousOrder = (): void => {
            if (request === latestRequest) {
                sort.value = previous;
            }
        };

        reload({
            onFinish: () => {
                if (request === latestRequest) {
                    loading.value = false;
                }
            },
            onError: keepPreviousOrder,
            onCancel: keepPreviousOrder,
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
