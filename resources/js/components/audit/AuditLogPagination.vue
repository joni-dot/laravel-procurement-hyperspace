<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import type { UseListReloadReturn } from '@/composables/useListReload';
import type { CursorPaginated } from '@/types';

/**
 * Newer and Older links for the audit log and the history pages, which are never counted (they only grow), so
 * they have no page numbers. Like Pagination, the links wait for the list's reload while one is pending.
 */
const props = defineProps<{
    paginator: CursorPaginated<unknown>;
    /** The list's reload, when the list shows placeholder rows while another page loads (the audit log). */
    list?: UseListReloadReturn;
}>();

const newerVisit = props.list?.linkVisit() ?? {};
const olderVisit = props.list?.linkVisit() ?? {};

const waitingForList = computed(() => props.list?.loading.value ?? false);
const linkClass = 'aria-disabled:pointer-events-none aria-disabled:opacity-50';
</script>

<template>
    <nav
        v-if="paginator.prev_page_url || paginator.next_page_url"
        :aria-label="$t('Pagination')"
        class="flex justify-end gap-2"
    >
        <Button
            v-if="paginator.prev_page_url"
            variant="outline"
            size="sm"
            :class="linkClass"
            as-child
        >
            <Link
                :href="paginator.prev_page_url"
                :aria-disabled="waitingForList || undefined"
                preserve-scroll
                preserve-state
                v-bind="newerVisit"
            >
                <ChevronLeft /> {{ $t('Newer') }}
            </Link>
        </Button>
        <Button v-else variant="outline" size="sm" disabled>
            <ChevronLeft /> {{ $t('Newer') }}
        </Button>

        <Button
            v-if="paginator.next_page_url"
            variant="outline"
            size="sm"
            :class="linkClass"
            as-child
        >
            <Link
                :href="paginator.next_page_url"
                :aria-disabled="waitingForList || undefined"
                preserve-scroll
                preserve-state
                v-bind="olderVisit"
            >
                {{ $t('Older') }} <ChevronRight />
            </Link>
        </Button>
        <Button v-else variant="outline" size="sm" disabled>
            {{ $t('Older') }} <ChevronRight />
        </Button>
    </nav>
</template>
