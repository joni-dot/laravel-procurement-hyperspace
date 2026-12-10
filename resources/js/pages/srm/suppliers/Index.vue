<script setup lang="ts">
import { Head, Link, router } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { FileUp, Plus, Search, TriangleAlert } from '@lucide/vue';
import { computed, reactive, watch } from 'vue';
import SupplierController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierController';
import SupplierImportController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierImportController';
import { DataTable, DataTableColumnMenu } from '@/components/data-table';
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import RiskLevelBadge from '@/components/srm/risk/RiskLevelBadge.vue';
import SupplierStatusBadge from '@/components/srm/suppliers/SupplierStatusBadge.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { useColumnSettings } from '@/composables/useColumnSettings';
import type { ReloadCallbacks } from '@/composables/useListReload';
import { useListReload } from '@/composables/useListReload';
import { useServerSort } from '@/composables/useServerSort';
import type { DataTableColumn, Paginated, TableSort } from '@/types';
import type {
    Category,
    RiskLevel,
    SelectOption,
    SupplierListItem,
    SupplierStatus,
} from '@/types/srm';
import { trans } from '@/lib/i18n';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            { title: trans('Suppliers'), href: SupplierController.index() },
        ],
    }),
});

const props = defineProps<{
    suppliers: Paginated<SupplierListItem>;
    filters: {
        search: string;
        status: SupplierStatus | null;
        risk: RiskLevel | null;
        category: number | null;
        archived: boolean;
        missing_certificates: boolean;
        certificates_expiring: boolean;
        rating_overdue: boolean;
        contracts_action_soon: boolean;
        sort: TableSort;
    };
    statuses: SelectOption[];
    riskLevels: SelectOption[];
    categories: Category[];
    hiddenColumns: string[];
    can: { create: boolean; viewContracts: boolean };
}>();

const TABLE_KEY = 'srm.suppliers';
const DEFAULT_SORT: TableSort = { column: 'name', direction: 'asc' };

const columns = computed<DataTableColumn[]>(() => [
    // Long names, places and category lists wrap, and a word too long for its column breaks, so Risk and
    // Status stay in view on a laptop.
    {
        key: 'name',
        label: trans('Name'),
        sortable: true,
        hideable: false,
        class: 'min-w-48 whitespace-normal wrap-anywhere',
    },
    { key: 'supplier_number', label: trans('Supplier no.'), sortable: true },
    {
        key: 'location',
        label: trans('Location'),
        sortable: true,
        class: 'min-w-32 whitespace-normal wrap-anywhere',
    },
    {
        key: 'categories',
        label: trans('Categories'),
        class: 'min-w-40 whitespace-normal wrap-anywhere',
    },
    {
        key: 'latest_rating_score',
        label: trans('Rating'),
        sortable: true,
        class: 'whitespace-nowrap',
    },
    { key: 'risk_level', label: trans('Risk') },
    { key: 'status', label: trans('Status'), sortable: true },
]);

const { hiddenColumns, toggle: toggleColumn } = useColumnSettings(
    TABLE_KEY,
    props.hiddenColumns,
);

const filters = reactive({
    search: props.filters.search,
    status: props.filters.status ?? '',
    risk: props.filters.risk ?? '',
    category: props.filters.category ?? '',
    archived: props.filters.archived,
    missingCertificates: props.filters.missing_certificates,
    certificatesExpiring: props.filters.certificates_expiring,
    ratingOverdue: props.filters.rating_overdue,
    contractsActionSoon: props.filters.contracts_action_soon,
});

function loadList(callbacks: ReloadCallbacks): void {
    router.get(
        SupplierController.index.url(),
        {
            ...sorting.queryParams(),
            search: filters.search || undefined,
            status: filters.status || undefined,
            risk: filters.risk || undefined,
            category: filters.category || undefined,
            archived: filters.archived ? 1 : undefined,
            missing_certificates: filters.missingCertificates ? 1 : undefined,
            certificates_expiring: filters.certificatesExpiring ? 1 : undefined,
            rating_overdue: filters.ratingOverdue ? 1 : undefined,
            contracts_action_soon: filters.contractsActionSoon ? 1 : undefined,
        },
        {
            only: ['suppliers', 'filters'],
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
    () => filters.search,
    useDebounceFn(() => list.reload(), 300),
);
watch(
    () => [
        filters.status,
        filters.risk,
        filters.category,
        filters.archived,
        filters.missingCertificates,
        filters.certificatesExpiring,
        filters.ratingOverdue,
        filters.contractsActionSoon,
    ],
    () => list.reload(),
);
</script>

<template>
    <Head :title="$t('Suppliers')" />

    <div class="flex flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="
                    filters.archived
                        ? $t('Archived suppliers')
                        : $t('Suppliers')
                "
                :description="
                    $t(
                        'Find suppliers by name, supplier number, business ID or VAT number',
                    )
                "
                class="mb-0"
            />
            <div v-if="can.create" class="flex flex-wrap gap-2">
                <Button variant="outline" as-child>
                    <Link :href="SupplierImportController.create()">
                        <FileUp /> {{ $t('Import') }}
                    </Link>
                </Button>
                <Button as-child>
                    <Link :href="SupplierController.create()">
                        <Plus /> {{ $t('New supplier') }}
                    </Link>
                </Button>
            </div>
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full max-w-sm">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    v-model="filters.search"
                    type="search"
                    :placeholder="$t('Search suppliers')"
                    :aria-label="$t('Search suppliers')"
                    class="pl-9"
                />
            </div>
            <NativeSelect
                v-model="filters.status"
                :aria-label="$t('Filter by status')"
                class="w-44"
            >
                <option value="">{{ $t('All statuses') }}</option>
                <option
                    v-for="status in statuses"
                    :key="status.value"
                    :value="status.value"
                >
                    {{ status.label }}
                </option>
            </NativeSelect>
            <NativeSelect
                v-model="filters.risk"
                :aria-label="$t('Filter by risk')"
                class="w-40"
            >
                <option value="">{{ $t('All risk levels') }}</option>
                <option
                    v-for="level in riskLevels"
                    :key="level.value"
                    :value="level.value"
                >
                    {{ $t(':level risk', { level: level.label }) }}
                </option>
            </NativeSelect>
            <NativeSelect
                v-model="filters.category"
                :aria-label="$t('Filter by category')"
                class="w-52"
            >
                <option value="">{{ $t('All categories') }}</option>
                <option
                    v-for="category in categories"
                    :key="category.id"
                    :value="category.id"
                >
                    {{ category.name }}
                </option>
            </NativeSelect>
            <Label class="flex items-center gap-2 font-normal">
                <Checkbox v-model="filters.missingCertificates" />
                {{ $t('Missing certificates') }}
            </Label>
            <Label class="flex items-center gap-2 font-normal">
                <Checkbox v-model="filters.certificatesExpiring" />
                {{ $t('Certificates expiring') }}
            </Label>
            <Label class="flex items-center gap-2 font-normal">
                <Checkbox v-model="filters.ratingOverdue" />
                {{ $t('Rating overdue') }}
            </Label>
            <Label
                v-if="can.viewContracts"
                class="flex items-center gap-2 font-normal"
            >
                <Checkbox v-model="filters.contractsActionSoon" />
                {{ $t('Contracts needing action') }}
            </Label>
            <Label class="flex items-center gap-2 font-normal">
                <Checkbox v-model="filters.archived" />
                {{ $t('Show archived') }}
            </Label>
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
            :rows="suppliers.data"
            row-key="id"
            :label="$t('Suppliers')"
            :empty-text="$t('No suppliers found.')"
            :sort="sorting.sort.value"
            :loading="list.loading.value"
            :sort-loading="sorting.loading.value"
            :hidden-columns="hiddenColumns"
            @update:sort="sorting.setSort"
        >
            <template #cell-name="{ row: supplier }">
                <Link
                    :href="SupplierController.show({ supplier: supplier.id })"
                    class="font-medium hover:underline"
                >
                    {{ supplier.name }}
                </Link>
                <p
                    v-if="supplier.missing_certificates.length > 0"
                    class="mt-1 flex items-center gap-1 text-xs text-red-600 dark:text-red-400"
                >
                    <TriangleAlert class="size-3.5 shrink-0" />
                    {{
                        $t('Missing: :certificates', {
                            certificates:
                                supplier.missing_certificates.join(', '),
                        })
                    }}
                </p>
            </template>
            <template #cell-supplier_number="{ row: supplier }">
                <span class="text-muted-foreground">
                    {{ supplier.supplier_number }}
                </span>
            </template>
            <template #cell-location="{ row: supplier }">
                {{
                    [supplier.city, supplier.country].filter(Boolean).join(', ')
                }}
            </template>
            <template #cell-categories="{ row: supplier }">
                <span class="text-muted-foreground">
                    {{ supplier.categories.join(', ') }}
                </span>
            </template>
            <template #cell-latest_rating_score="{ row: supplier }">
                {{ supplier.latest_rating_score ?? '—' }}
            </template>
            <template #cell-risk_level="{ row: supplier }">
                <RiskLevelBadge :level="supplier.risk_level" />
            </template>
            <template #cell-status="{ row: supplier }">
                <SupplierStatusBadge :status="supplier.status" />
            </template>
        </DataTable>

        <Pagination :paginator="suppliers" :list="list" />
    </div>
</template>
