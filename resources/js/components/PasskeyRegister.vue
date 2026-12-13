<script setup lang="ts">
import { usePasskeyRegister } from '@laravel/passkeys/vue';
import { ref } from 'vue';
import FormField from '@/components/FormField.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { trans } from '@/lib/i18n';

const emit = defineEmits<{
    success: [];
}>();

const getDefaultPasskeyName = () => {
    const ua = navigator.userAgent;

    const browser = [
        { pattern: /Edg|Edge/, name: 'Edge' },
        { pattern: /OPR|Opera|OPiOS/, name: 'Opera' },
        { pattern: /Firefox|FxiOS/, name: 'Firefox' },
        { pattern: /Chrome|CriOS/, name: 'Chrome' },
        { pattern: /Safari/, name: 'Safari' },
    ].find(({ pattern }) => pattern.test(ua))?.name;

    const os = [
        { pattern: /iPhone/, name: 'iPhone' },
        { pattern: /iPad|Macintosh(?=.*Mobile)/, name: 'iPad' },
        { pattern: /Android/, name: 'Android' },
        { pattern: /Mac/, name: 'Mac' },
        { pattern: /Windows/, name: 'Windows' },
    ].find(({ pattern }) => pattern.test(ua))?.name;

    if (browser && os) {
        return trans(':browser on :os', { browser, os });
    }

    return browser ?? os ?? '';
};

const name = ref(getDefaultPasskeyName());
const showForm = ref(false);

const { register, isLoading, error, isSupported } = usePasskeyRegister({
    onSuccess: () => {
        name.value = '';
        showForm.value = false;
        emit('success');
    },
});

// Said, not shown by a disabled button: a disabled button can't be reached by keyboard, so it explains nothing.
const missingName = ref(false);

const handleSubmit = async (event: Event) => {
    event.preventDefault();

    missingName.value = !name.value.trim();
    if (missingName.value) {
        document.getElementById('passkey-name')?.focus();

        return;
    }

    await register(name.value);
};

const handleCancel = () => {
    showForm.value = false;
    name.value = '';
};
</script>

<template>
    <div v-if="!isSupported" class="text-sm text-muted-foreground">
        {{ $t('Passkeys are not supported in this browser.') }}
    </div>

    <Button v-else-if="!showForm" variant="outline" @click="showForm = true">
        {{ $t('Add passkey') }}
    </Button>

    <form
        v-else
        @submit="handleSubmit"
        class="space-y-4 rounded-lg border border-border bg-muted/50 p-4"
    >
        <!-- At most 255 characters, as the server allows: a longer name was refused only after the device had
             already made the passkey. -->
        <FormField
            id="passkey-name"
            :label="$t('Passkey name')"
            :hint="$t('A name helps you identify this passkey later.')"
            :error="
                missingName && !name.trim()
                    ? $t('Enter a name for the passkey.')
                    : (error ?? undefined)
            "
        >
            <Input
                id="passkey-name"
                type="text"
                v-model="name"
                maxlength="255"
                :placeholder="$t('e.g., MacBook Pro, iPhone')"
                class="mt-1 block w-full border-foreground/20"
                v-focus
            />
        </FormField>

        <div class="flex gap-2">
            <Button type="submit" :disabled="isLoading">
                {{ isLoading ? $t('Registering...') : $t('Register passkey') }}
            </Button>
            <Button type="button" variant="ghost" @click="handleCancel">
                {{ $t('Cancel') }}
            </Button>
        </div>
    </form>
</template>
