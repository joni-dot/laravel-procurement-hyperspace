<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ShowSupplierHistoryController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ShowSupplierHistoryController';
import SupplierController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierController';
import AuditHistory from '@/components/audit/AuditHistory.vue';
import Heading from '@/components/Heading.vue';
import { trans } from '@/lib/i18n';
import type { AuditHistoryEntry, CursorPaginated } from '@/types';
import { supplierBreadcrumbs } from '@/lib/srm/supplierBreadcrumbs';

defineOptions({
    layout: (props: { supplier: { id: number; name: string } }) =>
        supplierBreadcrumbs(props.supplier, {
            title: trans('History'),
            href: ShowSupplierHistoryController({
                supplier: props.supplier.id,
            }),
        }),
});

defineProps<{
    supplier: { id: number; name: string };
    history: CursorPaginated<AuditHistoryEntry>;
}>();
</script>

<template>
    <Head :title="$t(':name: history', { name: supplier.name })" />

    <div class="flex max-w-5xl flex-col gap-8 p-4">
        <Heading
            :title="$t('History')"
            :description="
                $t(
                    'Every change to :name and what belongs to it, newest first.',
                    { name: supplier.name },
                )
            "
            class="mb-0"
        />

        <AuditHistory :history="history" />
    </div>
</template>
