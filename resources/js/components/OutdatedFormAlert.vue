<script setup lang="ts">
import { router } from '@inertiajs/vue3';
import { AlertCircle } from '@lucide/vue';
import { onUnmounted, useId, useTemplateRef } from 'vue';
import { Alert, AlertDescription } from '@/components/ui/alert';
import { Button } from '@/components/ui/button';

/**
 * Shown when the server refused a save because the record changed after the form was opened
 * (App\Forms\FormVersion): by someone else, in another tab, or by this form before Back brought it back.
 */
defineProps<{
    /** The form's `form_version` error; nothing is shown without one. */
    message?: string;
}>();

const reloadButton = useTemplateRef<InstanceType<typeof Button>>('reload');

// The way on is Reload, so focus goes there after every refused save: it brings the message into view and is
// read out with it. Not only when the message first appears: a second Save from the same form brings the same
// message, which changes nothing on the page, while the disabled Save button has sent focus to the page itself.
// After the save has finished and a frame later, because Inertia scrolls the refused page back to the top after
// drawing it.
let refused = false;
const stopListeningForErrors = router.on('error', (event) => {
    refused = 'form_version' in event.detail.errors;
});
const stopListeningForFinish = router.on('finish', () => {
    if (refused) {
        refused = false;
        window.setTimeout(() =>
            requestAnimationFrame(() =>
                (reloadButton.value?.$el as HTMLElement | undefined)?.focus(),
            ),
        );
    }
});
onUnmounted(() => {
    stopListeningForErrors();
    stopListeningForFinish();
});

const messageId = useId();

function reload(): void {
    // A fresh visit, not a partial reload: the form has to start again from the saved values and version.
    router.visit(window.location.href, {
        preserveState: false,
        preserveScroll: false,
        replace: true,
    });
}
</script>

<template>
    <Alert
        v-if="message"
        variant="destructive"
        role="alert"
        data-test="outdated-form"
    >
        <AlertCircle class="size-4" />
        <AlertDescription class="gap-3">
            <p :id="messageId">{{ message }}</p>
            <Button
                ref="reload"
                type="button"
                variant="outline"
                size="sm"
                :aria-describedby="messageId"
                @click="reload"
            >
                {{ $t('Reload page') }}
            </Button>
        </AlertDescription>
    </Alert>
</template>
