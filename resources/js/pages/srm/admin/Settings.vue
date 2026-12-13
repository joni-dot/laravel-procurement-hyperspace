<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import SettingsController from '@/actions/App/Modules/Srm/Http/Controllers/Admin/SettingsController';
import FormField from '@/components/FormField.vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Spinner } from '@/components/ui/spinner';
import { trans } from '@/lib/i18n';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: trans('Supplier settings'),
                href: SettingsController.edit(),
            },
        ],
    }),
});

defineProps<{
    reminderEmail: string | null;
}>();
</script>

<template>
    <Head :title="$t('Supplier settings')" />

    <div class="flex max-w-xl flex-col gap-6 p-4">
        <Heading :title="$t('Supplier settings')" class="mb-0" />

        <Form
            v-bind="SettingsController.update.form()"
            :options="{ preserveScroll: true }"
            class="space-y-6"
            v-slot="{ errors, processing }"
        >
            <FormField
                id="reminder_email"
                :label="$t('Reminder email')"
                :hint="
                    $t(
                        'Certificate and contract reminders that have no responsible buyer or contract owner to go to are emailed here, e.g. a shared procurement mailbox.',
                    )
                "
                :error="errors.reminder_email"
            >
                <Input
                    id="reminder_email"
                    type="email"
                    name="reminder_email"
                    :default-value="reminderEmail ?? ''"
                    :placeholder="$t('procurement@example.com')"
                    autocomplete="off"
                />
            </FormField>

            <Button type="submit" :disabled="processing">
                <Spinner v-if="processing" />
                {{ $t('Save') }}
            </Button>
        </Form>
    </div>
</template>
