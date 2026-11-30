<script setup lang="ts" generic="Row extends Record<string, unknown>">
import { computed } from 'vue';
import DataTableSortButton from '@/components/data-table/DataTableSortButton.vue';
import { visibleColumns } from '@/components/data-table/visibleColumns';
import { Skeleton } from '@/components/ui/skeleton';
import {
    Table,
    TableBody,
    TableCell,
    TableHead,
    TableHeader,
    TableRow,
} from '@/components/ui/table';
import { cn } from '@/lib/utils';
import type { DataTableColumn, TableSort } from '@/types';

/**
 * A list table in the style of shadcn-vue's data table: sortable headings and a choice of columns.
 * The order itself comes from the server (or from the page, for a list loaded whole): this component
 * only shows the current order and asks for a new one. While `loading` (a slow reload of the list, for
 * a new order or new filters), the rows give way to placeholder rows of the same height, so the table never
 * jumps or dims. `sortLoading` also turns the sorted column's arrow into a spinner.
 */
const props = withDefaults(
    defineProps<{
        columns: DataTableColumn[];
        rows: Row[];
        /** The field that identifies a row. */
        rowKey: keyof Row & string;
        /** What the table lists, for screen readers. */
        label: string;
        emptyText: string;
        sort?: TableSort | null;
        loading?: boolean;
        sortLoading?: boolean;
        hiddenColumns?: string[];
    }>(),
    {
        sort: null,
        loading: false,
        sortLoading: false,
        hiddenColumns: () => [],
    },
);

const emit = defineEmits<{
    'update:sort': [sort: TableSort];
}>();

defineSlots<{
    /** A column's cell, when it needs more than the field's text: `#cell-name="{ row }"`. */
    [key in `cell-${string}`]: (slotProps: { row: Row }) => unknown;
}>();

const shownColumns = computed(() =>
    visibleColumns(props.columns, props.hiddenColumns),
);

/** Placeholder rows keep the table's height, so the page doesn't jump while the new order loads. */
const placeholderRowCount = computed(() => Math.max(props.rows.length, 3));

function directionOf(column: DataTableColumn): 'asc' | 'desc' | null {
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

function cellClass(column: DataTableColumn): string {
    return cn(
        'px-4 py-3',
        column.align === 'right' && 'text-right',
        column.class,
    );
}

function text(row: Row, column: DataTableColumn): string {
    const value = row[column.key];

    return value === null || value === undefined ? '' : String(value);
}
</script>

<template>
    <div class="overflow-x-auto rounded-xl border">
        <Table :aria-label="label" :aria-busy="loading || undefined">
            <TableHeader class="bg-muted/50 text-muted-foreground">
                <TableRow class="hover:bg-transparent">
                    <TableHead
                        v-for="column in shownColumns"
                        :key="column.key"
                        scope="col"
                        :aria-sort="ariaSort(column)"
                        :class="
                            cn(
                                'h-auto px-4 py-3 text-muted-foreground',
                                column.align === 'right' && 'text-right',
                            )
                        "
                    >
                        <DataTableSortButton
                            v-if="column.sortable"
                            :label="column.label"
                            :direction="directionOf(column)"
                            :loading="
                                sortLoading && sort?.column === column.key
                            "
                            @sort="sortBy(column)"
                        />
                        <span v-else :class="column.hideLabel && 'sr-only'">
                            {{ column.label }}
                        </span>
                    </TableHead>
                </TableRow>
            </TableHeader>

            <TableBody v-if="loading" data-test="table-skeleton">
                <TableRow
                    v-for="n in placeholderRowCount"
                    :key="n"
                    class="hover:bg-transparent"
                >
                    <TableCell
                        v-for="column in shownColumns"
                        :key="column.key"
                        :class="cellClass(column)"
                    >
                        <Skeleton class="h-4 w-3/4 max-w-48" />
                    </TableCell>
                </TableRow>
                <TableRow class="sr-only">
                    <TableCell :colspan="shownColumns.length" role="status">
                        {{ $t('Loading rows') }}
                    </TableCell>
                </TableRow>
            </TableBody>

            <TableBody v-else>
                <TableRow
                    v-for="row in rows"
                    :key="String(row[rowKey])"
                    class="hover:bg-muted/30"
                >
                    <TableCell
                        v-for="column in shownColumns"
                        :key="column.key"
                        :class="cellClass(column)"
                    >
                        <slot :name="`cell-${column.key}`" :row="row">
                            {{ text(row, column) }}
                        </slot>
                    </TableCell>
                </TableRow>
                <TableRow v-if="rows.length === 0" class="hover:bg-transparent">
                    <TableCell
                        :colspan="shownColumns.length"
                        class="px-4 py-10 text-center text-muted-foreground"
                    >
                        {{ emptyText }}
                    </TableCell>
                </TableRow>
            </TableBody>
        </Table>
    </div>
</template>
