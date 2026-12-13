<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ContractController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ContractController';
import SupplierController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierController';
import ContractForm from '@/components/srm/contracts/ContractForm.vue';
import Heading from '@/components/Heading.vue';
import type { ContractFormOptions } from '@/types/srm';
import { trans } from '@/lib/i18n';
import { supplierBreadcrumbs } from '@/lib/srm/supplierBreadcrumbs';

defineOptions({
    layout: (props: { supplier: { id: number; name: string } }) =>
        supplierBreadcrumbs(props.supplier, {
            title: trans('New contract'),
            href: ContractController.create({ supplier: props.supplier.id }),
        }),
});

const props = defineProps<
    ContractFormOptions & {
        supplier: { id: number; name: string };
    }
>();
</script>

<template>
    <Head :title="$t('New contract')" />

    <div class="p-4">
        <Heading :title="$t('New contract')" :description="supplier.name" />
        <ContractForm
            :action="ContractController.store.form({ supplier: supplier.id })"
            :cancel-href="
                SupplierController.show.url({ supplier: supplier.id })
            "
            :submit-label="$t('Create contract')"
            :options="props"
        />
    </div>
</template>
