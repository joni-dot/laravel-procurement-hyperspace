<script setup lang="ts">
import { ArrowDown, ArrowUp, ArrowUpDown } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import type { SortDirection } from '@/types';

/**
 * A column heading that sorts the list when clicked. While the new order loads, the arrow becomes a
 * spinner, so the person sees which column is being sorted.
 */
defineProps<{
    label: string;
    /** The current direction when the list is sorted by this column, otherwise null. */
    direction: SortDirection | null;
    loading: boolean;
}>();

defineEmits<{
    sort: [];
}>();
</script>

<template>
    <Button
        variant="ghost"
        size="sm"
        class="-ml-3 h-8 data-[state=open]:bg-accent"
        @click="$emit('sort')"
    >
        {{ label }}
        <Spinner v-if="loading" class="text-muted-foreground" />
        <ArrowUp v-else-if="direction === 'asc'" aria-hidden="true" />
        <ArrowDown v-else-if="direction === 'desc'" aria-hidden="true" />
        <ArrowUpDown
            v-else
            class="text-muted-foreground/70"
            aria-hidden="true"
        />
    </Button>
</template>
