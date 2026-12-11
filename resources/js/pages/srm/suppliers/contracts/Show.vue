<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { History, Pencil, Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import ContractController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ContractController';
import ShowContractHistoryController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/ShowContractHistoryController';
import UploadContractDocumentController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/UploadContractDocumentController';
import CommentSection from '@/components/srm/comments/CommentSection.vue';
import ConfirmActionDialog from '@/components/ConfirmActionDialog.vue';
import ContractHealthBadge from '@/components/srm/contracts/ContractHealthBadge.vue';
import DocumentList from '@/components/srm/documents/DocumentList.vue';
import Heading from '@/components/Heading.vue';
import DetailItem from '@/components/srm/suppliers/DetailItem.vue';
import { Button } from '@/components/ui/button';
import { formatDate, formatMoney } from '@/lib/format';
import type { CommentFeed, ContractDetails } from '@/types/srm';
import { trans } from '@/lib/i18n';
import { supplierBreadcrumbs } from '@/lib/srm/supplierBreadcrumbs';

defineOptions({
    layout: (props: {
        supplier: { id: number; name: string };
        contract: { id: number; title: string };
    }) =>
        supplierBreadcrumbs(props.supplier, {
            title: props.contract.title,
            href: ContractController.show({
                supplier: props.supplier.id,
                contract: props.contract.id,
            }),
        }),
});

const props = defineProps<{
    supplier: { id: number; name: string };
    contract: ContractDetails;
    comments: CommentFeed;
    can: { update: boolean; comment: boolean };
}>();

const route = { supplier: props.supplier.id, contract: props.contract.id };

const isConfirmingDelete = ref(false);

function optionalDate(date: string | null): string | null {
    return date ? formatDate(date) : null;
}

const value = computed(() => {
    const { value, currency_code, value_period } = props.contract;

    return value && currency_code
        ? trans(':amount :period', {
              amount: formatMoney(value, currency_code),
              period: value_period ?? '',
          }).trim()
        : null;
});

const renewal = computed(() => {
    const { auto_renews, renewal_term_months } = props.contract;

    return auto_renews
        ? trans('Renews automatically for :months months at a time', {
              months: renewal_term_months ?? '',
          })
        : trans('Does not renew automatically');
});

const reminders = computed(() => {
    const days = props.contract.reminder_days;

    return days.length > 0
        ? trans(':days days before', {
              days: days.join(` ${trans('and')} `),
          })
        : trans('No reminders');
});
</script>

<template>
    <Head :title="contract.title" />

    <div class="flex max-w-5xl flex-col gap-8 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <div class="space-y-2">
                <Heading
                    :title="contract.title"
                    :description="
                        $t(':type with :supplier', {
                            type: contract.type,
                            supplier: supplier.name,
                        })
                    "
                    class="mb-0"
                />
                <ContractHealthBadge :health="contract.health" />
            </div>

            <div class="flex gap-2">
                <template v-if="can.update">
                    <Button variant="outline" as-child>
                        <Link :href="ContractController.edit(route)">
                            <Pencil /> {{ $t('Edit') }}
                        </Link>
                    </Button>
                    <Button
                        variant="outline"
                        @click="isConfirmingDelete = true"
                    >
                        <Trash2 /> {{ $t('Delete') }}
                    </Button>
                </template>
                <Button variant="outline" as-child>
                    <Link
                        :href="ShowContractHistoryController(route)"
                        data-test="contract-history-link"
                    >
                        <History /> {{ $t('History') }}
                    </Link>
                </Button>
            </div>
        </div>

        <dl
            class="grid gap-6 rounded-xl border p-6 sm:grid-cols-2 lg:grid-cols-3"
        >
            <DetailItem
                :label="$t('Contract number')"
                :value="contract.contract_number"
            />
            <DetailItem :label="$t('Contract owner')" :value="contract.owner" />
            <DetailItem :label="$t('Value')" :value="value" />
            <DetailItem
                :label="$t('Start date')"
                :value="optionalDate(contract.starts_on)"
            />
            <DetailItem
                :label="$t('End date')"
                :value="optionalDate(contract.ends_on)"
            />
            <DetailItem :label="$t('Renewal')" :value="renewal" />
            <DetailItem
                v-if="contract.auto_renews"
                :label="$t('Last day to cancel')"
                :value="optionalDate(contract.action_by)"
            />
            <DetailItem
                v-if="contract.auto_renews"
                :label="$t('Notice period')"
                :value="
                    contract.notice_period_days === null
                        ? null
                        : $t(':days days', {
                              days: contract.notice_period_days,
                          })
                "
            />
            <DetailItem :label="$t('Email reminders')" :value="reminders" />
            <DetailItem
                v-if="contract.notes"
                :label="$t('Notes')"
                class="sm:col-span-2 lg:col-span-3"
            >
                <p class="whitespace-pre-line">{{ contract.notes }}</p>
            </DetailItem>
        </dl>

        <DocumentList
            :title="$t('Documents')"
            :supplier-id="supplier.id"
            :documents="contract.documents"
            :upload-action="UploadContractDocumentController.form(route)"
            :can-edit="can.update"
        />

        <CommentSection
            :supplier-id="supplier.id"
            :contract-id="contract.id"
            :feed="comments"
            :can-comment="can.comment"
        />
    </div>

    <ConfirmActionDialog
        v-model:open="isConfirmingDelete"
        :action="ContractController.destroy.form(route)"
        :title="$t('Delete :name?', { name: contract.title })"
        :description="
            $t(
                'The contract, its documents, comments and reminders are removed permanently. To keep the record, set its status to Terminated instead.',
            )
        "
        :confirm-label="$t('Delete')"
    />
</template>
