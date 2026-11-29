import { computed, ref, toValue } from 'vue';
import type { ComputedRef, MaybeRefOrGetter, Ref } from 'vue';
import type { SortDirection, TableSort } from '@/types';

export type SortValue = string | number | boolean | null | undefined;

export type UseClientSortReturn<Row> = {
    sort: Ref<TableSort | null>;
    setSort: (sort: TableSort) => void;
    sortedRows: ComputedRef<Row[]>;
};

/**
 * Sorting in the page, for a list that is loaded whole (a few dozen rows at most). `values` says how
 * to read each sortable column from a row. Empty values go last in both directions, and rows that
 * compare equal keep the order the server gave them.
 */
export function useClientSort<Row>(
    rows: MaybeRefOrGetter<Row[]>,
    values: Record<string, (row: Row) => SortValue>,
    initial: TableSort | null = null,
): UseClientSortReturn<Row> {
    const sort = ref<TableSort | null>(initial);

    const sortedRows = computed(() => {
        const list = [...toValue(rows)];
        const current = sort.value;
        const value = current ? values[current.column] : undefined;

        if (!current || !value) {
            return list;
        }

        return list.sort((a, b) =>
            compareValues(value(a), value(b), current.direction),
        );
    });

    function setSort(next: TableSort): void {
        sort.value = { ...next };
    }

    return { sort, setSort, sortedRows };
}

/**
 * Orders two values in the given direction. Empty ones (null, undefined, '') go last whichever the
 * direction, like the server's NULLS LAST, so the direction is applied only to two real values.
 */
export function compareValues(
    a: SortValue,
    b: SortValue,
    direction: SortDirection = 'asc',
): number {
    const aEmpty = a === null || a === undefined || a === '';
    const bEmpty = b === null || b === undefined || b === '';

    if (aEmpty || bEmpty) {
        return aEmpty && bEmpty ? 0 : aEmpty ? 1 : -1;
    }

    const ascending = compareFilledValues(a, b);

    return direction === 'desc' ? -ascending : ascending;
}

function compareFilledValues(a: SortValue, b: SortValue): number {
    if (typeof a === 'number' && typeof b === 'number') {
        return a - b;
    }

    if (typeof a === 'boolean' && typeof b === 'boolean') {
        return Number(a) - Number(b);
    }

    return collator.compare(String(a), String(b));
}

// One collator for every comparison: localeCompare() would build a new one each time, which made
// ordering 3,000 package titles take ten times longer.
const collator = new Intl.Collator(undefined, {
    numeric: true,
    sensitivity: 'base',
});
