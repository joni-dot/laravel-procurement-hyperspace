<script setup lang="ts">
import { Head, setLayoutProps } from '@inertiajs/vue3';
import ContractController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ContractController';
import ShowContractHistoryController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ShowContractHistoryController';
import SupplierController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierController';
import AuditHistory from '@/components/audit/AuditHistory.vue';
import Heading from '@/components/Heading.vue';
import { trans } from '@/lib/i18n';
import type { AuditHistoryEntry, CursorPaginated } from '@/types';

const props = defineProps<{
    supplier: { id: number; name: string };
    contract: { id: number; title: string };
    history: CursorPaginated<AuditHistoryEntry>;
}>();

const route = { supplier: props.supplier.id, contract: props.contract.id };

setLayoutProps({
    breadcrumbs: [
        { title: trans('Suppliers'), href: SupplierController.index() },
        {
            title: props.supplier.name,
            href: SupplierController.show({ supplier: props.supplier.id }),
        },
        { title: props.contract.title, href: ContractController.show(route) },
        {
            title: trans('History'),
            href: ShowContractHistoryController(route),
        },
    ],
});
</script>

<template>
    <Head :title="$t(':name: history', { name: contract.title })" />

    <div class="flex max-w-5xl flex-col gap-8 p-4">
        <Heading
            :title="$t('History')"
            :description="
                $t(
                    'Every change to :name, its documents and comments, newest first.',
                    { name: contract.title },
                )
            "
            class="mb-0"
        />

        <AuditHistory :history="history" />
    </div>
</template>
