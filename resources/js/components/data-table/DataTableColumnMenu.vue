<script setup lang="ts">
import { Settings2 } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuCheckboxItem,
    DropdownMenuContent,
    DropdownMenuLabel,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import type { DataTableColumn, TableSort } from '@/types';

/**
 * The "Columns" menu of a table: a checkbox for every column that may be hidden. The column the list
 * is ordered by stays, so the order never becomes invisible.
 */
const props = withDefaults(
    defineProps<{
        columns: DataTableColumn[];
        hiddenColumns: string[];
        sort?: TableSort | null;
    }>(),
    { sort: null },
);

const emit = defineEmits<{
    toggle: [columnKey: string];
}>();

const hideableColumns = computed(() =>
    props.columns.filter((column) => column.hideable !== false),
);
</script>

<template>
    <DropdownMenu>
        <DropdownMenuTrigger as-child>
            <Button variant="outline" size="sm">
                <Settings2 /> {{ $t('Columns') }}
            </Button>
        </DropdownMenuTrigger>
        <DropdownMenuContent align="end" class="min-w-44">
            <DropdownMenuLabel>{{ $t('Shown columns') }}</DropdownMenuLabel>
            <DropdownMenuSeparator />
            <DropdownMenuCheckboxItem
                v-for="column in hideableColumns"
                :key="column.key"
                :model-value="!hiddenColumns.includes(column.key)"
                :disabled="column.key === sort?.column"
                @select.prevent="emit('toggle', column.key)"
            >
                {{ column.label }}
                <span
                    v-if="column.key === sort?.column"
                    class="ml-auto text-xs text-muted-foreground"
                >
                    {{ $t('Sorted by') }}
                </span>
            </DropdownMenuCheckboxItem>
        </DropdownMenuContent>
    </DropdownMenu>
</template>
