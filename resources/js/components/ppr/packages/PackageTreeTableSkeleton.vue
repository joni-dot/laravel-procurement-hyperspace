<script setup lang="ts">
import HorizontalScroll from '@/components/HorizontalScroll.vue';
import { computed } from 'vue';
import PackageTreeColumns from '@/components/ppr/packages/PackageTreeColumns.vue';
import { Skeleton } from '@/components/ui/skeleton';
import { widthRemBesidesNumber } from '@/lib/ppr/packageColumns';
import { packageTableWidths } from '@/lib/ppr/packageTableWidths';
import type { DataTableColumn, TableSort } from '@/types';

/**
 * Stands in for the package table while its rows load: the same headings and columns, and a few grey
 * rows about as tall as real ones, so the page doesn't jump when the packages arrive.
 */
const props = defineProps<{
    // The shown columns, the same ones the table will draw.
    columns: DataTableColumn[];
    sort: TableSort | null;
}>();

defineEmits<{
    'update:sort': [sort: TableSort];
}>();

// Room for a sub-package number such as "P100-ELE-0001.01".
const widths = computed(() =>
    packageTableWidths(1, 16, widthRemBesidesNumber(props.columns)),
);

// Bars of different lengths, so the rows read as a table of text rather than a grid.
const titleWidths = ['w-48', 'w-36', 'w-56', 'w-40', 'w-44', 'w-32'];
const ROW_COUNT = 8;

// The shape of each column's placeholder; a column not listed here stays empty.
const BAR_CLASSES: Readonly<Record<string, string>> = {
    number: 'ml-7 h-4 w-28',
    status: 'h-5 w-16 rounded-full',
    next_milestone: 'h-4 w-28',
    need_date: 'h-4 w-20',
    expected: 'h-4 w-20',
    float: 'ml-auto h-4 w-8',
    type: 'h-4 w-16',
    owner: 'h-4 w-20',
    buyer: 'h-4 w-20',
};

function barClass(column: DataTableColumn, row: number): string | undefined {
    if (column.key === 'title') {
        return `h-4 max-w-full ${titleWidths[row % titleWidths.length]}`;
    }

    return BAR_CLASSES[column.key];
}
</script>

<template>
    <HorizontalScroll :label="$t('Packages')" class="rounded-xl border">
        <span class="sr-only" role="status">{{ $t('Loading…') }}</span>
        <table
            class="w-full table-fixed text-sm"
            :style="{ minWidth: widths.table }"
            :aria-label="$t('Packages')"
            aria-busy="true"
            data-test="package-table-skeleton"
        >
            <PackageTreeColumns
                :columns="columns"
                :number-column-width="widths.numberColumn"
                :sort="sort"
                @update:sort="$emit('update:sort', $event)"
            />
            <tbody class="divide-y" aria-hidden="true">
                <tr v-for="row in ROW_COUNT" :key="row" class="h-13">
                    <td
                        v-for="column in columns"
                        :key="column.key"
                        class="px-4 py-2"
                    >
                        <Skeleton
                            v-if="barClass(column, row)"
                            :class="barClass(column, row)"
                        />
                    </td>
                </tr>
            </tbody>
        </table>
    </HorizontalScroll>
</template>
