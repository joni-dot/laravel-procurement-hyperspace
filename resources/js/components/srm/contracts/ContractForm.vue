<script setup lang="ts">
import { Form, Link } from '@inertiajs/vue3';
import { computed, ref } from 'vue';
import type { RouteFormDefinition } from '@/wayfinder';
import ReminderDaysInput from '@/components/srm/certificates/ReminderDaysInput.vue';
import FormField from '@/components/FormField.vue';
import InputError from '@/components/InputError.vue';
import OutdatedFormAlert from '@/components/OutdatedFormAlert.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import type { ContractFormData, ContractFormOptions } from '@/types/srm';
import { trans } from '@/lib/i18n';
import { clearReminderBoxErrors } from '@/lib/srm/reminderErrors';

const DEFAULT_REMINDER_DAYS = [60, 14];

const props = defineProps<{
    action: RouteFormDefinition<'post'>;
    cancelHref: string;
    submitLabel: string;
    options: ContractFormOptions;
    contract?: ContractFormData;
    /** The edit form's version (App\Forms\FormVersion); a new contract has none. */
    formVersion?: string;
}>();

const contractTypeId = ref(props.contract?.contract_type_id ?? '');
const status = ref(props.contract?.status ?? 'active');
const ownerUserId = ref(props.contract?.owner_user_id ?? '');
const endsOn = ref(props.contract?.ends_on ?? '');
const autoRenews = ref(props.contract?.auto_renews ?? false);
const currencyCode = ref(props.contract?.currency_code ?? '');
const valuePeriod = ref(props.contract?.value_period ?? '');
const notes = ref(props.contract?.notes ?? '');
const reminderDays = ref<(number | string)[]>(
    props.contract?.reminder_days ?? DEFAULT_REMINDER_DAYS,
);

// The version the form was opened with, kept as it was: a refused save reloads the page's props, and taking
// the new version from them would let the next click save this form's old values after all.
const openedVersion = props.formVersion;

const reminderTarget = computed(() =>
    autoRenews.value
        ? trans('Counted back from the last day to cancel.')
        : trans('Counted back from the end date.'),
);

// Each box's spoken name says what it counts back from, as the line above the boxes does.
function reminderBoxLabel(number: number): string {
    return autoRenews.value
        ? trans('Reminder :number, days before the last day to cancel', {
              number: String(number),
          })
        : trans('Reminder :number, days before the end date', {
              number: String(number),
          });
}
</script>

<template>
    <Form
        v-bind="action"
        class="max-w-3xl space-y-10"
        v-slot="{ errors, processing, clearErrors }"
    >
        <input
            v-if="openedVersion"
            type="hidden"
            name="form_version"
            :value="openedVersion"
        />
        <section class="space-y-4">
            <h2 class="text-base font-medium">{{ $t('Basic information') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField
                    id="title"
                    :label="$t('Title')"
                    :error="errors.title"
                    class="sm:col-span-2"
                >
                    <Input
                        id="title"
                        name="title"
                        :default-value="contract?.title"
                        required
                        v-focus
                    />
                </FormField>
                <FormField
                    id="contract_number"
                    :label="$t('Contract number')"
                    :error="errors.contract_number"
                >
                    <Input
                        id="contract_number"
                        name="contract_number"
                        :default-value="contract?.contract_number ?? ''"
                    />
                </FormField>
                <FormField
                    id="contract_type_id"
                    :label="$t('Type')"
                    :error="errors.contract_type_id"
                >
                    <NativeSelect
                        id="contract_type_id"
                        v-model="contractTypeId"
                        name="contract_type_id"
                        required
                    >
                        <option value="" disabled>
                            {{ $t('Choose a type') }}
                        </option>
                        <option
                            v-for="type in options.contractTypes"
                            :key="type.id"
                            :value="type.id"
                        >
                            {{ type.name }}
                        </option>
                    </NativeSelect>
                </FormField>
                <FormField
                    id="status"
                    :label="$t('Status')"
                    :error="errors.status"
                >
                    <NativeSelect id="status" v-model="status" name="status">
                        <option
                            v-for="option in options.statuses"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </FormField>
                <FormField
                    id="owner_user_id"
                    :label="$t('Contract owner')"
                    :hint="
                        $t(
                            'Gets the reminders in their bell and daily summary email. If empty, the supplier\'s responsible buyer gets them; without one, they are emailed to the reminder email an admin sets in Supplier settings, if one is set.',
                        )
                    "
                    :error="errors.owner_user_id"
                >
                    <NativeSelect
                        id="owner_user_id"
                        v-model="ownerUserId"
                        name="owner_user_id"
                    >
                        <option value="">{{ $t('Nobody yet') }}</option>
                        <option
                            v-for="owner in options.owners"
                            :key="owner.id"
                            :value="owner.id"
                        >
                            {{ owner.name }}
                        </option>
                    </NativeSelect>
                </FormField>
            </div>
        </section>

        <section class="space-y-4">
            <h2 class="text-base font-medium">{{ $t('Dates and renewal') }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <FormField
                    id="starts_on"
                    :label="$t('Start date')"
                    :error="errors.starts_on"
                >
                    <Input
                        id="starts_on"
                        type="date"
                        name="starts_on"
                        :default-value="contract?.starts_on ?? ''"
                    />
                </FormField>
                <FormField
                    id="ends_on"
                    :label="$t('End date')"
                    :hint="$t('Leave empty if it runs until further notice')"
                    :error="errors.ends_on"
                >
                    <Input
                        id="ends_on"
                        v-model="endsOn"
                        type="date"
                        name="ends_on"
                    />
                </FormField>
            </div>

            <Label class="flex items-center gap-2 font-normal">
                <Checkbox v-model="autoRenews" name="auto_renews" value="1" />
                {{ $t('Renews automatically unless cancelled') }}
            </Label>

            <div v-if="autoRenews" class="grid gap-4 sm:grid-cols-2">
                <FormField
                    id="renewal_term_months"
                    :label="$t('Renews for (months)')"
                    :error="errors.renewal_term_months"
                >
                    <Input
                        id="renewal_term_months"
                        type="text"
                        inputmode="numeric"
                        name="renewal_term_months"
                        required
                        :default-value="contract?.renewal_term_months ?? 12"
                    />
                </FormField>
                <FormField
                    id="notice_period_days"
                    :label="$t('Notice period (days)')"
                    :hint="
                        $t('How long before the end date it must be cancelled')
                    "
                    :error="errors.notice_period_days"
                >
                    <Input
                        id="notice_period_days"
                        type="text"
                        inputmode="numeric"
                        name="notice_period_days"
                        :default-value="contract?.notice_period_days ?? 90"
                    />
                </FormField>
            </div>

            <fieldset class="space-y-2">
                <legend class="text-sm font-medium">
                    {{ $t('Reminders') }}
                </legend>
                <p v-if="!endsOn" class="text-sm text-muted-foreground">
                    {{ $t('Set an end date to get reminders.') }}
                </p>
                <template v-else>
                    <p class="text-sm text-muted-foreground">
                        {{ reminderTarget }}
                    </p>
                    <ReminderDaysInput
                        id="reminder-days"
                        v-model="reminderDays"
                        :unit-label="$t('days before')"
                        :box-label="reminderBoxLabel"
                        :errors="errors"
                        @removed="clearReminderBoxErrors(errors, clearErrors)"
                    />
                </template>
                <InputError :message="errors.reminder_days" />
            </fieldset>
        </section>

        <section class="space-y-4">
            <h2 class="text-base font-medium">{{ $t('Value') }}</h2>
            <div class="grid gap-4 sm:grid-cols-3">
                <FormField
                    id="value"
                    :label="$t('Amount')"
                    :error="errors.value"
                >
                    <Input
                        id="value"
                        type="text"
                        inputmode="decimal"
                        name="value"
                        :default-value="contract?.value ?? ''"
                    />
                </FormField>
                <FormField
                    id="currency_code"
                    :label="$t('Currency')"
                    :error="errors.currency_code"
                >
                    <NativeSelect
                        id="currency_code"
                        v-model="currencyCode"
                        name="currency_code"
                    >
                        <option value="">{{ $t('Not set') }}</option>
                        <option
                            v-for="option in options.currencies"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </FormField>
                <FormField
                    id="value_period"
                    :label="$t('Period')"
                    :error="errors.value_period"
                >
                    <NativeSelect
                        id="value_period"
                        v-model="valuePeriod"
                        name="value_period"
                    >
                        <option value="">{{ $t('Not set') }}</option>
                        <option
                            v-for="option in options.valuePeriods"
                            :key="option.value"
                            :value="option.value"
                        >
                            {{ option.label }}
                        </option>
                    </NativeSelect>
                </FormField>
            </div>
        </section>

        <FormField id="notes" :label="$t('Notes')" :error="errors.notes">
            <Textarea
                id="notes"
                v-model="notes"
                name="notes"
                rows="4"
                maxlength="5000"
            />
        </FormField>

        <OutdatedFormAlert :message="errors.form_version" />

        <div class="flex items-center gap-2">
            <Button type="submit" :disabled="processing">
                <Spinner v-if="processing" />
                {{ submitLabel }}
            </Button>
            <Button variant="ghost" as-child>
                <Link :href="cancelHref">{{ $t('Cancel') }}</Link>
            </Button>
        </div>
    </Form>
</template>
