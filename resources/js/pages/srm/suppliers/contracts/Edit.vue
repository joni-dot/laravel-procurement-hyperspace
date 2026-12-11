<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ContractController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ContractController';
import ContractForm from '@/components/srm/contracts/ContractForm.vue';
import Heading from '@/components/Heading.vue';
import type { ContractFormData, ContractFormOptions } from '@/types/srm';
import { trans } from '@/lib/i18n';
import { supplierBreadcrumbs } from '@/lib/srm/supplierBreadcrumbs';

defineOptions({
    layout: (props: {
        supplier: { id: number; name: string };
        contract: { id: number; title: string };
    }) =>
        supplierBreadcrumbs(
            props.supplier,
            {
                title: props.contract.title,
                href: ContractController.show({
                    supplier: props.supplier.id,
                    contract: props.contract.id,
                }),
            },
            {
                title: trans('Edit'),
                href: ContractController.edit({
                    supplier: props.supplier.id,
                    contract: props.contract.id,
                }),
            },
        ),
});

const props = defineProps<
    ContractFormOptions & {
        supplier: { id: number; name: string };
        contract: ContractFormData;
        formVersion: string;
    }
>();

const route = { supplier: props.supplier.id, contract: props.contract.id };
</script>

<template>
    <Head :title="$t('Edit :name', { name: contract.title })" />

    <div class="p-4">
        <Heading
            :title="$t('Edit :name', { name: contract.title })"
            :description="supplier.name"
        />
        <ContractForm
            :action="ContractController.update.form(route)"
            :cancel-href="ContractController.show.url(route)"
            :submit-label="$t('Save changes')"
            :options="props"
            :contract="contract"
            :form-version="formVersion"
        />
    </div>
</template>
