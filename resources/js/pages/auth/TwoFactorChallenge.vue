<script setup lang="ts">
// The heading follows this page's own state (code or recovery code), and the store is reset when it closes.
// oxlint-disable-next-line no-restricted-imports
import { Form, Head, resetLayoutProps, setLayoutProps } from '@inertiajs/vue3';
import { computed, onUnmounted, ref, watchEffect } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import {
    InputOTP,
    InputOTPGroup,
    InputOTPSlot,
} from '@/components/ui/input-otp';
import { trans } from '@/lib/i18n';
import { store } from '@/routes/two-factor/login';
import type { TwoFactorConfigContent } from '@/types';

const showRecoveryInput = ref<boolean>(false);
const code = ref<string>('');

const authConfigContent = computed<TwoFactorConfigContent>(() => {
    if (showRecoveryInput.value) {
        return {
            title: trans('Recovery code'),
            description: trans(
                'Please confirm access to your account by entering one of your emergency recovery codes.',
            ),
            buttonText: trans('log in using an authentication code'),
        };
    }

    return {
        title: trans('Authentication code'),
        description: trans(
            'Enter the authentication code provided by your authenticator application.',
        ),
        buttonText: trans('log in using a recovery code'),
    };
});

watchEffect(() => {
    setLayoutProps({
        title: authConfigContent.value.title,
        description: authConfigContent.value.description,
    });
});

// Layout props set here outlive this page; without the reset, the next sign-in page (such as
// "Confirm password") would keep this page's heading.
onUnmounted(() => resetLayoutProps());

const toggleRecoveryMode = (clearErrors: () => void): void => {
    showRecoveryInput.value = !showRecoveryInput.value;
    clearErrors();
    code.value = '';
};
</script>

<template>
    <Head :title="$t('Two-factor authentication')" />

    <div class="space-y-6">
        <template v-if="!showRecoveryInput">
            <Form
                v-bind="store.form()"
                class="space-y-4"
                reset-on-error
                @error="code = ''"
                #default="{ errors, processing, clearErrors }"
            >
                <input type="hidden" name="code" :value="code" />
                <div
                    class="flex flex-col items-center justify-center space-y-3 text-center"
                >
                    <!-- On the box around the code: the code component has no single element of its own. -->
                    <div
                        class="flex w-full items-center justify-center"
                        v-focus
                    >
                        <InputOTP
                            id="otp"
                            v-model="code"
                            :maxlength="6"
                            :disabled="processing"
                            :aria-label="$t('Authentication code')"
                        >
                            <InputOTPGroup>
                                <InputOTPSlot
                                    v-for="index in 6"
                                    :key="index"
                                    :index="index - 1"
                                />
                            </InputOTPGroup>
                        </InputOTP>
                    </div>
                    <InputError :message="errors.code" field="otp" />
                </div>
                <Button type="submit" class="w-full" :disabled="processing">{{
                    $t('Continue')
                }}</Button>
                <div class="text-center text-sm text-muted-foreground">
                    <!-- Plain text, not a span: Vue drops the space at the end of an element, which ran the words together. -->
                    {{ $t('or you can') }}
                    <button
                        type="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                        @click="() => toggleRecoveryMode(clearErrors)"
                    >
                        {{ authConfigContent.buttonText }}
                    </button>
                </div>
            </Form>
        </template>

        <template v-else>
            <Form
                v-bind="store.form()"
                class="space-y-4"
                reset-on-error
                #default="{ errors, processing, clearErrors }"
            >
                <Input
                    id="recovery_code"
                    name="recovery_code"
                    type="text"
                    :aria-label="$t('Recovery code')"
                    :placeholder="$t('Enter recovery code')"
                    v-focus
                    required
                />
                <InputError
                    :message="errors.recovery_code"
                    field="recovery_code"
                />
                <Button type="submit" class="w-full" :disabled="processing">{{
                    $t('Continue')
                }}</Button>

                <div class="text-center text-sm text-muted-foreground">
                    <!-- Plain text, not a span: Vue drops the space at the end of an element, which ran the words together. -->
                    {{ $t('or you can') }}
                    <button
                        type="button"
                        class="text-foreground underline decoration-neutral-300 underline-offset-4 transition-colors duration-300 ease-out hover:decoration-current! dark:decoration-neutral-500"
                        @click="() => toggleRecoveryMode(clearErrors)"
                    >
                        {{ authConfigContent.buttonText }}
                    </button>
                </div>
            </Form>
        </template>
    </div>
</template>
