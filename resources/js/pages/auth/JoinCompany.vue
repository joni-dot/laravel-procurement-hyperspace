<script setup lang="ts">
import { Form, Head } from '@inertiajs/vue3';
import { ref } from 'vue';
import InvitationController from '@/actions/App/Http/Controllers/InvitationController';
import JoinCompanyController from '@/actions/App/Http/Controllers/JoinCompanyController';
import ConfirmActionDialog from '@/components/ConfirmActionDialog.vue';
import { Button } from '@/components/ui/button';
import { trans } from '@/lib/i18n';

defineOptions({
    layout: () => ({
        title: trans('Invitation'),
    }),
});

defineProps<{
    invitation: { id: number; companyName: string; role: string };
}>();

// Declining can't be undone by the person (only a new invitation brings it back), so it asks first, as on the
// Invitations page.
const isDeclining = ref(false);
</script>

<template>
    <Head :title="$t('Invitation')" />

    <div class="space-y-6 text-center">
        <h2 class="text-lg font-medium">
            {{
                $t('Join :company as :role', {
                    company: invitation.companyName,
                    role: invitation.role,
                })
            }}
        </h2>

        <div class="flex justify-center gap-2">
            <Button
                type="button"
                variant="secondary"
                @click="isDeclining = true"
            >
                {{ $t('Decline') }}
            </Button>
            <Form
                v-bind="
                    JoinCompanyController.form({ invitation: invitation.id })
                "
                v-slot="{ processing }"
            >
                <Button type="submit" :disabled="processing">
                    {{ $t('Accept') }}
                </Button>
            </Form>
        </div>
    </div>

    <ConfirmActionDialog
        v-if="isDeclining"
        :action="
            InvitationController.destroy.form({
                invitation: invitation.id,
            })
        "
        :title="$t('Decline this invitation?')"
        :description="
            $t(
                'You won\'t join :company. To join later, ask the company to invite you again.',
                { company: invitation.companyName },
            )
        "
        :confirm-label="$t('Decline')"
        v-model:open="isDeclining"
    />
</template>
