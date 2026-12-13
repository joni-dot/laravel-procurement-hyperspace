<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { Search } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import ProjectController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ProjectController';
import { DataTable, DataTableColumnMenu } from '@/components/data-table';
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import CreateProjectDialog from '@/components/ppr/projects/CreateProjectDialog.vue';
import { Input } from '@/components/ui/input';
import { useColumnSettings } from '@/composables/useColumnSettings';
import type { ReloadCallbacks } from '@/composables/useListReload';
import { useListReload } from '@/composables/useListReload';
import { useServerSort } from '@/composables/useServerSort';
import { trans } from '@/lib/i18n';
import type { DataTableColumn, Paginated, TableSort } from '@/types';
import type { PersonOption, ProjectListItem } from '@/types/ppr';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: trans('Projects'), href: ProjectController.index() },
        ],
    }),
});

const props = defineProps<{
    projects: Paginated<ProjectListItem>;
    filters: { search: string; sort: TableSort };
    hiddenColumns: string[];
    can: { create: boolean };
    managerOptions?: PersonOption[];
}>();

const TABLE_KEY = 'ppr.projects';
const DEFAULT_SORT: TableSort = { column: 'name', direction: 'asc' };

const columns = computed<DataTableColumn[]>(() => [
    { key: 'code', label: trans('Code'), sortable: true, class: 'font-mono' },
    { key: 'name', label: trans('Name'), sortable: true, hideable: false },
    { key: 'my_role', label: trans('Your role'), sortable: true },
    {
        key: 'members_count',
        label: trans('Members'),
        sortable: true,
        align: 'right',
    },
]);

const { hiddenColumns, toggle: toggleColumn } = useColumnSettings(
    TABLE_KEY,
    props.hiddenColumns,
);

const search = ref(props.filters.search);

function loadList(callbacks: ReloadCallbacks): void {
    router.get(
        ProjectController.index.url(),
        { ...sorting.queryParams(), search: search.value || undefined },
        {
            only: ['projects', 'filters'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...callbacks,
        },
    );
}

const list = useListReload(loadList);
const sorting = useServerSort(props.filters.sort, DEFAULT_SORT, list);

watch(
    search,
    useDebounceFn(() => list.reload(), 300),
);

// Admins see every project of the company (Project::visibleTo()), everyone else only their own.
const page = usePage();
const seesEveryProject = computed(() => page.props.auth.user.role === 'admin');

const description = computed(() =>
    seesEveryProject.value
        ? trans(
              "Every project in this company, including those you aren't a member of",
          )
        : trans('The projects you are a member of'),
);

const emptyText = computed(() => {
    // Only an address past the last page (an old bookmark, say) has rows to count but none to show.
    if (props.projects.total > 0) {
        return trans('No projects on this page.');
    }

    if (props.filters.search) {
        return trans('No projects found.');
    }

    return seesEveryProject.value
        ? trans('This company has no projects yet.')
        : trans('You are not a member of any project yet.');
});
</script>

<template>
    <Head :title="$t('Projects')" />

    <div class="flex flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('Projects')"
                :description="description"
                class="mb-0"
            />
            <CreateProjectDialog
                v-if="can.create"
                :manager-options="managerOptions"
            />
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full max-w-sm">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    :placeholder="$t('Search by name or code')"
                    :aria-label="$t('Search projects')"
                    class="pl-9"
                />
            </div>
            <div class="ml-auto">
                <DataTableColumnMenu
                    :columns="columns"
                    :sort="sorting.sort.value"
                    :hidden-columns="hiddenColumns"
                    @toggle="toggleColumn"
                />
            </div>
        </div>

        <DataTable
            :columns="columns"
            :rows="projects.data"
            row-key="id"
            :label="$t('Projects')"
            :empty-text="emptyText"
            :sort="sorting.sort.value"
            :loading="list.loading.value"
            :sort-loading="sorting.loading.value"
            :hidden-columns="hiddenColumns"
            @update:sort="sorting.setSort"
        >
            <template #cell-name="{ row: project }">
                <Link
                    :href="ProjectController.show({ project: project.id })"
                    class="font-medium hover:underline"
                >
                    {{ project.name }}
                </Link>
            </template>
            <template #cell-my_role="{ row: project }">
                {{ project.myRole ?? $t('Admin') }}
            </template>
            <template #cell-members_count="{ row: project }">
                {{ project.membersCount }}
            </template>
        </DataTable>

        <Pagination :paginator="projects" :list="list" />
    </div>
</template>
