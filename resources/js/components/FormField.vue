<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import { Label } from '@/components/ui/label';
import { useFieldDescription } from '@/composables/useFieldDescription';

const props = defineProps<{
    id: string;
    label: string;
    error?: string;
    hint?: string;
}>();

// The hint (a format, or what leaving the field empty means) is read with the field, not only seen.
useFieldDescription({
    field: () => props.id,
    description: () => `${props.id}-hint`,
    shown: () => Boolean(props.hint),
});
</script>

<template>
    <div class="grid content-start gap-2">
        <Label :for="id">{{ label }}</Label>
        <slot />
        <p v-if="hint" :id="`${id}-hint`" class="text-sm text-muted-foreground">
            {{ hint }}
        </p>
        <InputError :message="error" :field="id" />
    </div>
</template>
