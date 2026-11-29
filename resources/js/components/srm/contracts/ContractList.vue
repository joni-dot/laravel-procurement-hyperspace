<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { computed } from 'vue';
import ContractController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ContractController';
import { DataTable, DataTableColumnMenu } from '@/components/data-table';
import ContractHealthBadge from '@/components/srm/contracts/ContractHealthBadge.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { useClientSort } from '@/composables/useClientSort';
import { useColumnSettings } from '@/composables/useColumnSettings';
import { formatDate, formatMoney } from '@/lib/format';
import type { DataTableColumn } from '@/types';
import type { ContractHealth, ContractSummary } from '@/types/srm';
import { trans } from '@/lib/i18n';

const props = defineProps<{
    supplierId: number;
    contracts: ContractSummary[];
    canEdit: boolean;
    hiddenColumns: string[];
}>();

const TABLE_KEY = 'srm.contracts';

/** A contract's life from draft to its end, so sorting by status follows that order. */
const HEALTH_ORDER: Record<ContractHealth, number> = {
    draft: 0,
    active: 1,
    action_soon: 2,
    expired: 3,
    terminated: 4,
};

const columns = computed<DataTableColumn[]>(() => [
    { key: 'title', label: trans('Contract'), sortable: true, hideable: false },
    { key: 'action_by', label: trans('Date'), sortable: true },
    { key: 'value', label: trans('Value'), sortable: true },
    { key: 'health', label: trans('Status'), sortable: true },
]);

// The whole list is loaded with the supplier, so it is sorted in the page.
const sorting = useClientSort(() => props.contracts, {
    title: (contract) => contract.title,
    action_by: (contract) => contract.action_by,
    value: (contract) => (contract.value ? Number(contract.value) : null),
    health: (contract) => HEALTH_ORDER[contract.health],
});

const { hiddenColumns, toggle: toggleColumn } = useColumnSettings(
    TABLE_KEY,
    props.hiddenColumns,
);

function deadline(contract: ContractSummary): string {
    if (!contract.action_by) {
        return trans('No end date');
    }

    const date = formatDate(contract.action_by);

    return contract.auto_renews
        ? trans('Cancel by :date', { date })
        : trans('Ends :date', { date });
}

function value(contract: ContractSummary): string {
    if (!contract.value || !contract.currency_code) {
        return '—';
    }

    return trans(':amount :period', {
        amount: formatMoney(contract.value, contract.currency_code),
        period: contract.value_period ?? '',
    }).trim();
}
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <Heading variant="small" :title="$t('Contracts')" />
            <div class="flex flex-wrap items-center gap-2">
                <Button v-if="canEdit" variant="outline" size="sm" as-child>
                    <Link
                        :href="
                            ContractController.create({ supplier: supplierId })
                        "
                    >
                        <Plus /> {{ $t('Add contract') }}
                    </Link>
                </Button>
                <DataTableColumnMenu
                    :columns="columns"
                    :sort="sorting.sort.value"
                    :hidden-columns="hiddenColumns"
                    @toggle="toggleColumn"
                />
            </div>
        </div>

        <p v-if="contracts.length === 0" class="text-sm text-muted-foreground">
            {{ $t('No contracts yet.') }}
        </p>

        <DataTable
            v-else
            :columns="columns"
            :rows="sorting.sortedRows.value"
            row-key="id"
            :label="$t('Contracts')"
            :empty-text="$t('No contracts yet.')"
            :sort="sorting.sort.value"
            :hidden-columns="hiddenColumns"
            @update:sort="sorting.setSort"
        >
            <template #cell-title="{ row: contract }">
                <Link
                    :href="
                        ContractController.show({
                            supplier: supplierId,
                            contract: contract.id,
                        })
                    "
                    class="font-medium hover:underline"
                >
                    {{ contract.title }}
                </Link>
                <p class="text-muted-foreground">
                    {{ contract.type }}
                </p>
            </template>
            <template #cell-action_by="{ row: contract }">
                {{ deadline(contract) }}
            </template>
            <template #cell-value="{ row: contract }">
                {{ value(contract) }}
            </template>
            <template #cell-health="{ row: contract }">
                <ContractHealthBadge :health="contract.health" />
            </template>
        </DataTable>
    </section>
</template>
