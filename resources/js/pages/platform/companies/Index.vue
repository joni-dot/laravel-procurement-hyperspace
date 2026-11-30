<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import {
    FlaskConical,
    Pause,
    Pencil,
    Play,
    Plus,
    Search,
    UserPlus,
} from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import CompanyController from '@/actions/App/Http/Controllers/Platform/CompanyController';
import ReopenCompanyController from '@/actions/App/Http/Controllers/Platform/ReopenCompanyController';
import SuspendCompanyController from '@/actions/App/Http/Controllers/Platform/SuspendCompanyController';
import ConfirmActionDialog from '@/components/ConfirmActionDialog.vue';
import { DataTable, DataTableColumnMenu } from '@/components/data-table';
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import CompanyDialog from '@/components/platform/CompanyDialog.vue';
import FirstAdminDialog from '@/components/platform/FirstAdminDialog.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { useColumnSettings } from '@/composables/useColumnSettings';
import type { ReloadCallbacks } from '@/composables/useListReload';
import { useListReload } from '@/composables/useListReload';
import { useServerSort } from '@/composables/useServerSort';
import { formatDate } from '@/lib/format';
import type {
    DataTableColumn,
    Paginated,
    PlatformCompanyRow,
    TableSort,
} from '@/types';
import { trans } from '@/lib/i18n';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: trans('Companies'), href: CompanyController.index() },
        ],
    }),
});

const props = defineProps<{
    companies: Paginated<PlatformCompanyRow>;
    filters: { search: string; sort: TableSort };
    hiddenColumns: string[];
}>();

const TABLE_KEY = 'platform.companies';
const DEFAULT_SORT: TableSort = { column: 'name', direction: 'asc' };

const columns = computed<DataTableColumn[]>(() => [
    { key: 'name', label: trans('Name'), sortable: true, hideable: false },
    { key: 'slug', label: trans('Address'), sortable: true },
    { key: 'status', label: trans('Status'), sortable: true },
    { key: 'members', label: trans('Members'), sortable: true },
    { key: 'created_at', label: trans('Created'), sortable: true },
    {
        key: 'actions',
        label: trans('Actions'),
        hideLabel: true,
        hideable: false,
        align: 'right',
        class: 'whitespace-nowrap',
    },
]);

const { hiddenColumns, toggle: toggleColumn } = useColumnSettings(
    TABLE_KEY,
    props.hiddenColumns,
);

const isAdding = ref(false);
const isAddingDemo = ref(false);
const companyBeingEdited = ref<PlatformCompanyRow | null>(null);
const companyBeingSuspended = ref<PlatformCompanyRow | null>(null);
const companyBeingReopened = ref<PlatformCompanyRow | null>(null);
// Kept by id so the dialog follows the row through reloads, and closes once the company has an admin.
const companyNeedingAdminId = ref<number | null>(null);
const companyNeedingAdmin = computed(
    () =>
        props.companies.data.find(
            (company) =>
                company.id === companyNeedingAdminId.value &&
                company.first_admin_invitation !== null,
        ) ?? null,
);

const search = ref(props.filters.search);

function loadList(callbacks: ReloadCallbacks): void {
    router.get(
        CompanyController.index.url(),
        { ...sorting.queryParams(), search: search.value || undefined },
        {
            only: ['companies', 'filters'],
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

function memberSummary(company: PlatformCompanyRow): string {
    const count = company.active_members_count;
    const members =
        count === 1
            ? trans(':count member', { count })
            : trans(':count members', { count });

    return company.pending_invitations_count > 0
        ? trans(':members, :invited invited', {
              members,
              invited: company.pending_invitations_count,
          })
        : members;
}
</script>

<template>
    <Head :title="$t('Companies')" />

    <div class="flex flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('Companies')"
                :description="
                    $t(
                        'The companies using the service. You can\'t see their data, only who they are and how many people they have.',
                    )
                "
                class="mb-0"
            />
            <div class="flex flex-wrap gap-2">
                <Button variant="outline" @click="isAddingDemo = true">
                    <FlaskConical /> {{ $t('Create demo company') }}
                </Button>
                <Button @click="isAdding = true">
                    <Plus /> {{ $t('Add company') }}
                </Button>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full max-w-sm">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="search"
                    type="search"
                    :placeholder="$t('Search by name or address')"
                    :aria-label="$t('Search companies')"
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
            :rows="companies.data"
            row-key="id"
            :label="$t('Companies')"
            :empty-text="$t('No companies found.')"
            :sort="sorting.sort.value"
            :loading="list.loading.value"
            :sort-loading="sorting.loading.value"
            :hidden-columns="hiddenColumns"
            @update:sort="sorting.setSort"
        >
            <template #cell-name="{ row: company }">
                <span class="font-medium">{{ company.name }}</span>
                <Badge v-if="company.is_demo" variant="outline" class="ml-2">
                    {{ $t('Demo') }}
                </Badge>
            </template>
            <template #cell-slug="{ row: company }">
                <span class="font-mono text-xs">/{{ company.slug }}</span>
            </template>
            <template #cell-status="{ row: company }">
                <Badge
                    :variant="
                        company.is_suspended ? 'destructive' : 'secondary'
                    "
                >
                    {{ company.is_suspended ? $t('Suspended') : $t('Active') }}
                </Badge>
            </template>
            <template #cell-members="{ row: company }">
                {{ memberSummary(company) }}
            </template>
            <template #cell-created_at="{ row: company }">
                {{ formatDate(company.created_at) }}
            </template>
            <template #cell-actions="{ row: company }">
                <Button
                    v-if="company.first_admin_invitation"
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="
                        company.members_to_promote_count > 0
                            ? $t('Choose a new admin for :name', {
                                  name: company.name,
                              })
                            : $t('Invite the first admin of :name', {
                                  name: company.name,
                              })
                    "
                    @click="companyNeedingAdminId = company.id"
                >
                    <UserPlus />
                </Button>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="$t('Edit :name', { name: company.name })"
                    @click="companyBeingEdited = company"
                >
                    <Pencil />
                </Button>
                <Button
                    v-if="company.is_suspended"
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="$t('Reopen :name', { name: company.name })"
                    @click="companyBeingReopened = company"
                >
                    <Play />
                </Button>
                <Button
                    v-else
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="$t('Suspend :name', { name: company.name })"
                    @click="companyBeingSuspended = company"
                >
                    <Pause />
                </Button>
            </template>
        </DataTable>

        <Pagination :paginator="companies" :list="list" />
    </div>

    <CompanyDialog
        v-if="isAdding"
        :open="true"
        @update:open="isAdding = false"
    />

    <CompanyDialog
        v-if="isAddingDemo"
        demo
        :open="true"
        @update:open="isAddingDemo = false"
    />

    <CompanyDialog
        v-if="companyBeingEdited"
        :company="companyBeingEdited"
        :open="true"
        @update:open="companyBeingEdited = null"
    />

    <FirstAdminDialog
        v-if="companyNeedingAdmin"
        :company="companyNeedingAdmin"
        :open="true"
        @update:open="companyNeedingAdminId = null"
    />

    <ConfirmActionDialog
        v-if="companyBeingSuspended"
        :action="
            SuspendCompanyController.form({ company: companyBeingSuspended.id })
        "
        :title="$t('Suspend :name?', { name: companyBeingSuspended.name })"
        :description="
            $t(
                'Its members can\'t open the company until you reopen it. All its data is kept.',
            )
        "
        :confirm-label="$t('Suspend')"
        :open="true"
        @update:open="companyBeingSuspended = null"
    />

    <ConfirmActionDialog
        v-if="companyBeingReopened"
        :action="
            ReopenCompanyController.form({ company: companyBeingReopened.id })
        "
        :title="$t('Reopen :name?', { name: companyBeingReopened.name })"
        :description="
            $t(
                'Its members can open the company again, with all its data as it was.',
            )
        "
        :confirm-label="$t('Reopen')"
        :open="true"
        @update:open="companyBeingReopened = null"
    />
</template>
