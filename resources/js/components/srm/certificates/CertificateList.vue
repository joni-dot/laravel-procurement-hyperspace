<script setup lang="ts">
import { Download, Pencil, Plus, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import CertificateController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/CertificateController';
import { DataTable, DataTableColumnMenu } from '@/components/data-table';
import CertificateDialog from '@/components/srm/certificates/CertificateDialog.vue';
import CertificateStatusBadge from '@/components/srm/certificates/CertificateStatusBadge.vue';
import ConfirmActionDialog from '@/components/ConfirmActionDialog.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { useClientSort } from '@/composables/useClientSort';
import { useColumnSettings } from '@/composables/useColumnSettings';
import { formatDate, formatFileSize } from '@/lib/format';
import type { DataTableColumn } from '@/types';
import type {
    Certificate,
    CertificateStatus,
    CertificateType,
} from '@/types/srm';
import { trans } from '@/lib/i18n';

const props = defineProps<{
    supplierId: number;
    certificates: Certificate[];
    certificateTypes: CertificateType[];
    canEdit: boolean;
    responsibleBuyerGetsReminders: boolean;
    hiddenColumns: string[];
}>();

const TABLE_KEY = 'srm.certificates';

/** From fine to overdue, so sorting by status puts the ones needing attention together. */
const STATUS_ORDER: Record<CertificateStatus, number> = {
    valid: 0,
    expiring_soon: 1,
    expired: 2,
};

const columns = computed<DataTableColumn[]>(() => [
    { key: 'type', label: trans('Type'), sortable: true, hideable: false },
    { key: 'expires_on', label: trans('Valid until'), sortable: true },
    { key: 'status', label: trans('Status'), sortable: true },
    { key: 'file_name', label: trans('File') },
    ...(props.canEdit
        ? [
              {
                  key: 'actions',
                  label: trans('Actions'),
                  hideLabel: true,
                  hideable: false,
                  align: 'right',
                  class: 'whitespace-nowrap',
              } satisfies DataTableColumn,
          ]
        : []),
]);

// The whole list is loaded with the supplier, so it is sorted in the page.
const sorting = useClientSort(() => props.certificates, {
    type: (certificate) => certificate.type,
    expires_on: (certificate) => certificate.expires_on,
    status: (certificate) => STATUS_ORDER[certificate.status],
});

const { hiddenColumns, toggle: toggleColumn } = useColumnSettings(
    TABLE_KEY,
    props.hiddenColumns,
);

const isAdding = ref(false);
const certificateBeingEdited = ref<Certificate | null>(null);
const certificateBeingDeleted = ref<Certificate | null>(null);

function reminderSummary(certificate: Certificate): string {
    if (!certificate.expires_on || certificate.reminder_days.length === 0) {
        return trans('No reminders');
    }

    return trans('Reminders :days days before', {
        days: certificate.reminder_days.join(` ${trans('and')} `),
    });
}
</script>

<template>
    <section class="space-y-4">
        <div class="flex flex-wrap items-center justify-between gap-4">
            <Heading variant="small" :title="$t('Certificates')" />
            <div class="flex flex-wrap items-center gap-2">
                <Button
                    v-if="canEdit"
                    variant="outline"
                    size="sm"
                    @click="isAdding = true"
                >
                    <Plus /> {{ $t('Add certificate') }}
                </Button>
                <DataTableColumnMenu
                    :columns="columns"
                    :sort="sorting.sort.value"
                    :hidden-columns="hiddenColumns"
                    @toggle="toggleColumn"
                />
            </div>
        </div>

        <p
            v-if="certificates.length === 0"
            class="text-sm text-muted-foreground"
        >
            {{ $t('No certificates yet.') }}
        </p>

        <DataTable
            v-else
            :columns="columns"
            :rows="sorting.sortedRows.value"
            row-key="id"
            :label="$t('Certificates')"
            :empty-text="$t('No certificates yet.')"
            :sort="sorting.sort.value"
            :hidden-columns="hiddenColumns"
            @update:sort="sorting.setSort"
        >
            <template #cell-type="{ row: certificate }">
                <p class="font-medium">{{ certificate.type }}</p>
                <p v-if="certificate.reference" class="text-muted-foreground">
                    {{
                        $t('No. :reference', {
                            reference: certificate.reference,
                        })
                    }}
                </p>
            </template>
            <template #cell-expires_on="{ row: certificate }">
                <p>
                    {{
                        certificate.expires_on
                            ? formatDate(certificate.expires_on)
                            : $t('No expiry')
                    }}
                </p>
                <p class="text-muted-foreground">
                    {{ reminderSummary(certificate) }}
                </p>
            </template>
            <template #cell-status="{ row: certificate }">
                <CertificateStatusBadge :status="certificate.status" />
            </template>
            <template #cell-file_name="{ row: certificate }">
                <a
                    v-if="certificate.file_name"
                    :href="
                        CertificateController.show.url({
                            supplier: supplierId,
                            certificate: certificate.id,
                        })
                    "
                    class="inline-flex items-center gap-1 hover:underline"
                >
                    <Download class="size-4" />
                    <span class="max-w-48 truncate">{{
                        certificate.file_name
                    }}</span>
                    <span
                        v-if="certificate.file_size"
                        class="text-muted-foreground"
                        >({{ formatFileSize(certificate.file_size) }})</span
                    >
                </a>
                <span v-else class="text-muted-foreground">—</span>
            </template>
            <template #cell-actions="{ row: certificate }">
                <Button
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="$t('Edit :name', { name: certificate.type })"
                    @click="certificateBeingEdited = certificate"
                >
                    <Pencil />
                </Button>
                <Button
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="$t('Delete :name', { name: certificate.type })"
                    @click="certificateBeingDeleted = certificate"
                >
                    <Trash2 />
                </Button>
            </template>
        </DataTable>
    </section>

    <CertificateDialog
        v-if="isAdding"
        :supplier-id="supplierId"
        :certificate-types="certificateTypes"
        :responsible-buyer-gets-reminders="responsibleBuyerGetsReminders"
        :open="true"
        @update:open="isAdding = false"
    />

    <CertificateDialog
        v-if="certificateBeingEdited"
        :supplier-id="supplierId"
        :certificate-types="certificateTypes"
        :certificate="certificateBeingEdited"
        :responsible-buyer-gets-reminders="responsibleBuyerGetsReminders"
        :open="true"
        @update:open="certificateBeingEdited = null"
    />

    <ConfirmActionDialog
        v-if="certificateBeingDeleted"
        :action="
            CertificateController.destroy.form({
                supplier: supplierId,
                certificate: certificateBeingDeleted.id,
            })
        "
        :title="$t('Delete :name?', { name: certificateBeingDeleted.type })"
        :description="
            $t(
                'The certificate, its file and its reminders are removed permanently.',
            )
        "
        :confirm-label="$t('Delete')"
        :open="true"
        @update:open="certificateBeingDeleted = null"
    />
</template>
