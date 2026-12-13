<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import SupplierController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/SupplierController';
import Heading from '@/components/Heading.vue';
import SupplierForm from '@/components/srm/suppliers/SupplierForm.vue';
import type { SupplierFormData, SupplierFormOptions } from '@/types/srm';
import { trans } from '@/lib/i18n';
import { supplierBreadcrumbs } from '@/lib/srm/supplierBreadcrumbs';

defineOptions({
    layout: (props: { supplier: { id: number; name: string } }) =>
        supplierBreadcrumbs(props.supplier, {
            title: trans('Edit'),
            href: SupplierController.edit({ supplier: props.supplier.id }),
        }),
});

const props = defineProps<
    SupplierFormOptions & {
        supplier: SupplierFormData;
        formVersion: string;
    }
>();
</script>

<template>
    <Head :title="$t('Edit :name', { name: supplier.name })" />

    <div class="p-4">
        <Heading :title="$t('Edit :name', { name: supplier.name })" />
        <SupplierForm
            :action="SupplierController.update.form({ supplier: supplier.id })"
            :cancel-href="
                SupplierController.show.url({ supplier: supplier.id })
            "
            :submit-label="$t('Save changes')"
            :options="props"
            :supplier="supplier"
            :form-version="formVersion"
        />
    </div>
</template>
