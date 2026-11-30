<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { Button } from '@/components/ui/button';
import type { UseListReloadReturn } from '@/composables/useListReload';
import type { Paginated } from '@/types';

const props = defineProps<{
    paginator: Paginated<unknown>;
    /** The list's reload, when the list shows placeholder rows while another page loads. */
    list?: UseListReloadReturn;
}>();

const previousPageVisit = props.list?.linkVisit() ?? {};
const nextPageVisit = props.list?.linkVisit() ?? {};
</script>

<template>
    <nav
        v-if="paginator.total > 0"
        :aria-label="$t('Pagination')"
        class="flex items-center justify-between gap-4 text-sm text-muted-foreground"
    >
        <p>
            {{
                $t('Showing :from–:to of :total', {
                    from: paginator.from ?? 0,
                    to: paginator.to ?? 0,
                    total: paginator.total,
                })
            }}
        </p>

        <div class="flex gap-2">
            <Button
                variant="outline"
                size="sm"
                :disabled="!paginator.prev_page_url"
                :as-child="!!paginator.prev_page_url"
            >
                <Link
                    v-if="paginator.prev_page_url"
                    :href="paginator.prev_page_url"
                    preserve-scroll
                    preserve-state
                    v-bind="previousPageVisit"
                >
                    <ChevronLeft /> {{ $t('Previous') }}
                </Link>
                <template v-else><ChevronLeft /> {{ $t('Previous') }}</template>
            </Button>

            <Button
                variant="outline"
                size="sm"
                :disabled="!paginator.next_page_url"
                :as-child="!!paginator.next_page_url"
            >
                <Link
                    v-if="paginator.next_page_url"
                    :href="paginator.next_page_url"
                    preserve-scroll
                    preserve-state
                    v-bind="nextPageVisit"
                >
                    {{ $t('Next') }} <ChevronRight />
                </Link>
                <template v-else>{{ $t('Next') }} <ChevronRight /></template>
            </Button>
        </div>
    </nav>
</template>
