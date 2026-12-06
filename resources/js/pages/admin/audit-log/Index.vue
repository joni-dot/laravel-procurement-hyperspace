<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { computed, reactive, watch } from 'vue';
import ShowAuditLogController from '@/actions/App/Http/Controllers/Admin/ShowAuditLogController';
import AuditEntryList from '@/components/audit/AuditEntryList.vue';
import AuditLogPagination from '@/components/audit/AuditLogPagination.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import type { ReloadCallbacks } from '@/composables/useListReload';
import { useListReload } from '@/composables/useListReload';
import type { AuditHistoryEntry, CursorPaginated } from '@/types';
import { trans } from '@/lib/i18n';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: trans('Audit log'), href: ShowAuditLogController() },
        ],
    }),
});

const props = defineProps<{
    entries: CursorPaginated<AuditHistoryEntry>;
    filters: {
        person: number | null;
        type: string | null;
        from: string | null;
        to: string | null;
    };
    people: { id: number; name: string }[];
    types: { value: string; label: string }[];
}>();

const filters = reactive({
    person: props.filters.person ?? '',
    type: props.filters.type ?? '',
    from: props.filters.from ?? '',
    to: props.filters.to ?? '',
});

const filtered = computed(() =>
    Object.values(filters).some((value) => value !== ''),
);

function loadList(callbacks: ReloadCallbacks): void {
    const hasDates = filters.from !== '' || filters.to !== '';

    router.get(
        ShowAuditLogController.url(),
        {
            person: filters.person || undefined,
            type: filters.type || undefined,
            from: filters.from || undefined,
            to: filters.to || undefined,
            // A day starts at the reader's own midnight.
            tz: hasDates
                ? Intl.DateTimeFormat().resolvedOptions().timeZone
                : undefined,
        },
        {
            only: ['entries', 'filters'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...callbacks,
        },
    );
}

const list = useListReload(loadList);

watch(
    () => [filters.person, filters.type, filters.from, filters.to],
    () => list.reload(),
);

function clearFilters(): void {
    Object.assign(filters, { person: '', type: '', from: '', to: '' });
}
</script>

<template>
    <Head :title="$t('Audit log')" />

    <div class="flex flex-1 flex-col gap-6 p-4">
        <Heading
            :title="$t('Audit log')"
            :description="
                $t('Who changed what in this company, and when. Newest first.')
            "
            class="mb-0"
        />

        <div class="flex flex-wrap items-end gap-3">
            <NativeSelect
                v-model="filters.person"
                :aria-label="$t('Filter by person')"
                class="w-56"
            >
                <option value="">{{ $t('Everyone') }}</option>
                <option
                    v-for="person in people"
                    :key="person.id"
                    :value="person.id"
                >
                    {{ person.name }}
                </option>
            </NativeSelect>
            <NativeSelect
                v-model="filters.type"
                :aria-label="$t('Filter by record type')"
                class="w-56"
            >
                <option value="">{{ $t('All records') }}</option>
                <option
                    v-for="type in types"
                    :key="type.value"
                    :value="type.value"
                >
                    {{ type.label }}
                </option>
            </NativeSelect>
            <div class="flex flex-col gap-1">
                <Label for="audit-from" class="text-xs font-normal">{{
                    $t('From')
                }}</Label>
                <Input
                    id="audit-from"
                    v-model="filters.from"
                    type="date"
                    class="w-40"
                />
            </div>
            <div class="flex flex-col gap-1">
                <Label for="audit-to" class="text-xs font-normal">{{
                    $t('To')
                }}</Label>
                <Input
                    id="audit-to"
                    v-model="filters.to"
                    type="date"
                    class="w-40"
                />
            </div>
            <Button v-if="filtered" variant="ghost" @click="clearFilters">
                {{ $t('Clear filters') }}
            </Button>
        </div>

        <AuditEntryList
            :entries="entries.data"
            :loading="list.loading.value"
            :empty-text="
                filtered
                    ? $t('No changes match the filters.')
                    : $t('No changes have been recorded yet.')
            "
        />

        <AuditLogPagination :paginator="entries" :list="list" />
    </div>
</template>
