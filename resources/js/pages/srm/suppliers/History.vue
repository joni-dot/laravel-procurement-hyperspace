<script setup lang="ts">
import { Head, setLayoutProps } from '@inertiajs/vue3';
import ShowSupplierHistoryController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ShowSupplierHistoryController';
import SupplierController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierController';
import AuditHistory from '@/components/audit/AuditHistory.vue';
import Heading from '@/components/Heading.vue';
import { trans } from '@/lib/i18n';
import type { AuditHistoryEntry, CursorPaginated } from '@/types';

const props = defineProps<{
    supplier: { id: number; name: string };
    history: CursorPaginated<AuditHistoryEntry>;
}>();

setLayoutProps({
    breadcrumbs: [
        { title: trans('Suppliers'), href: SupplierController.index() },
        {
            title: props.supplier.name,
            href: SupplierController.show({ supplier: props.supplier.id }),
        },
        {
            title: trans('History'),
            href: ShowSupplierHistoryController({
                supplier: props.supplier.id,
            }),
        },
    ],
});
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
