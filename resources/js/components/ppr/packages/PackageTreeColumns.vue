<script setup lang="ts">
import { DataTableSortButton } from '@/components/data-table';
import { widthRemOf } from '@/lib/ppr/packageColumns';
import { cn } from '@/lib/utils';
import type { DataTableColumn, SortDirection, TableSort } from '@/types';

/**
 * The column widths and headings of the package table, shared with its loading placeholder. Only the
 * columns the person has chosen are drawn; a sortable heading asks for a new order when clicked.
 */
const props = defineProps<{
    // The shown columns, in order.
    columns: DataTableColumn[];
    numberColumnWidth: string;
    // The current order; null is the tree order.
    sort: TableSort | null;
}>();

const emit = defineEmits<{
    'update:sort': [sort: TableSort];
}>();

function directionOf(column: DataTableColumn): SortDirection | null {
    return props.sort?.column === column.key ? props.sort.direction : null;
}

function ariaSort(
    column: DataTableColumn,
): 'ascending' | 'descending' | 'none' | undefined {
    if (!column.sortable) {
        return undefined;
    }

    const direction = directionOf(column);

    return direction === 'asc'
        ? 'ascending'
        : direction === 'desc'
          ? 'descending'
          : 'none';
}

function sortBy(column: DataTableColumn): void {
    emit('update:sort', {
        column: column.key,
        direction: directionOf(column) === 'asc' ? 'desc' : 'asc',
    });
}

function widthOf(column: DataTableColumn): string | undefined {
    if (column.key === 'number') {
        return props.numberColumnWidth;
    }

    const rem = widthRemOf(column.key);

    return rem === undefined ? undefined : `${rem}rem`;
}
</script>

<template>
    <!-- Fixed widths, so the columns stay put while rows come and go during scrolling. -->
    <colgroup>
        <col
            v-for="column in columns"
            :key="column.key"
            :class="{ 'font-mono': column.key === 'number' }"
            :style="{ width: widthOf(column) }"
        />
    </colgroup>
    <thead class="bg-muted/50 text-left text-muted-foreground">
        <tr aria-rowindex="1">
            <th
                v-for="column in columns"
                :key="column.key"
                scope="col"
                :aria-sort="ariaSort(column)"
                :class="
                    cn(
                        'px-4 py-3 font-medium',
                        column.align === 'right' && 'text-right',
                    )
                "
            >
                <span v-if="column.key === 'actions'" class="sr-only">
                    {{ column.label }}
                </span>
                <DataTableSortButton
                    v-else-if="column.sortable"
                    :label="column.label"
                    :direction="directionOf(column)"
                    :loading="false"
                    @sort="sortBy(column)"
                />
                <template v-else>{{ column.label }}</template>
            </th>
        </tr>
    </thead>
</template>
