<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { ChevronLeft, ChevronRight } from '@lucide/vue';
import { computed } from 'vue';
import { Button } from '@/components/ui/button';
import type { UseListReloadReturn } from '@/composables/useListReload';
import type { Paginated } from '@/types';

const props = defineProps<{
    paginator: Paginated<unknown>;
    /**
     * The list's reload, when the list shows placeholder rows while another page loads. The links then
     * wait for the list: a click is dropped while a reload is pending, and once the placeholder rows
     * show, the links look disabled too (not sooner, so quick filters don't make them flicker). They stay
     * in place, marked aria-disabled, so keyboard focus isn't lost.
     */
    list?: UseListReloadReturn;
}>();

const previousPageVisit = props.list?.linkVisit() ?? {};
const nextPageVisit = props.list?.linkVisit() ?? {};

const waitingForList = computed(() => props.list?.loading.value ?? false);
const linkClass = 'aria-disabled:pointer-events-none aria-disabled:opacity-50';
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
                    v-bind="previousPageVisit"
                >
                    <ChevronLeft /> {{ $t('Previous') }}
                </Link>
            </Button>
            <Button v-else variant="outline" size="sm" disabled>
                <ChevronLeft /> {{ $t('Previous') }}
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
                    v-bind="nextPageVisit"
                >
                    {{ $t('Next') }} <ChevronRight />
                </Link>
            </Button>
            <Button v-else variant="outline" size="sm" disabled>
                {{ $t('Next') }} <ChevronRight />
            </Button>
        </div>
    </nav>
</template>
