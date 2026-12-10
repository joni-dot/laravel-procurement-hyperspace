<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed } from 'vue';
import { Skeleton } from '@/components/ui/skeleton';
import { auditActorName, auditChangeValue } from '@/lib/audit';
import { formatDateTime } from '@/lib/format';
import type { AuditHistoryEntry } from '@/types';

/**
 * Audit entries, newest first (README "Audit log"): who did what to which record, and each changed field from
 * old to new. The list of every history page (AuditHistory) and of the company's audit log; the server decides
 * which entries the reader may see.
 */
const props = withDefaults(
    defineProps<{
        entries: AuditHistoryEntry[];
        /** A slow reload of the list: placeholder rows instead of entries that no longer match (useListReload). */
        loading?: boolean;
        emptyText?: string;
    }>(),
    { loading: false, emptyText: undefined },
);

const placeholderCount = computed(() =>
    Math.min(Math.max(props.entries.length, 3), 10),
);
</script>

<template>
    <ol
        v-if="loading"
        class="divide-y rounded-xl border"
        aria-busy="true"
        data-test="audit-history-loading"
    >
        <li
            v-for="n in placeholderCount"
            :key="n"
            class="flex flex-col gap-2 px-4 py-3"
        >
            <Skeleton class="h-4 w-1/2 max-w-80" />
            <Skeleton class="h-3 w-1/3 max-w-48" />
        </li>
        <li class="sr-only" role="status">{{ $t('Loading rows') }}</li>
    </ol>

    <p
        v-else-if="entries.length === 0"
        class="rounded-xl border p-6 text-sm text-muted-foreground"
    >
        {{ emptyText ?? $t('No changes have been recorded yet.') }}
    </p>

    <ol v-else class="divide-y rounded-xl border" data-test="audit-history">
        <li
            v-for="entry in entries"
            :key="entry.id"
            class="flex flex-col gap-1.5 px-4 py-3 text-sm"
            data-test="audit-entry"
        >
            <div class="flex flex-wrap items-baseline justify-between gap-x-4">
                <!-- A long name (a link, say) wraps inside the card. -->
                <p class="min-w-0 wrap-break-word">
                    <span class="font-medium">{{ entry.event }}</span>
                    ·
                    {{ entry.subject.type }}
                    <template v-if="entry.subject.name !== null">
                        <Link
                            v-if="entry.subject.url !== null"
                            :href="entry.subject.url"
                            class="font-medium hover:underline"
                            >{{ entry.subject.name }}</Link
                        >
                        <span v-else class="font-medium">{{
                            entry.subject.name
                        }}</span>
                    </template>
                </p>
                <p class="text-xs text-muted-foreground">
                    {{ auditActorName(entry) }} ·
                    <time :datetime="entry.at">{{
                        formatDateTime(entry.at)
                    }}</time>
                </p>
            </div>

            <ul
                v-if="entry.changes.length > 0"
                class="flex flex-col gap-0.5 text-muted-foreground"
            >
                <li
                    v-for="change in entry.changes"
                    :key="change.field"
                    class="break-words"
                >
                    <template v-if="change.type === 'private'">
                        {{ $t(':field changed', { field: change.field }) }}
                    </template>
                    <template v-else>
                        <span class="text-foreground">{{ change.field }}:</span>
                        {{ auditChangeValue(change, change.old) }}
                        <span aria-hidden="true">→</span>
                        <span class="sr-only">{{ $t('to') }}</span>
                        {{ auditChangeValue(change, change.new) }}
                    </template>
                </li>
            </ul>
        </li>
    </ol>
</template>
