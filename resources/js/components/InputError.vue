<script setup lang="ts">
import { computed } from 'vue';
import { useFieldDescription } from '@/composables/useFieldDescription';

const props = defineProps<{
    message?: string;
    // The id of the field the message is about: while there is a message, the field is marked invalid and
    // described by it, so a screen reader reads the message with the field.
    field?: string;
}>();

const messageId = computed(() =>
    props.field ? `${props.field}-error` : undefined,
);

useFieldDescription({
    field: () => props.field,
    description: () => messageId.value,
    shown: () => Boolean(props.message),
    invalid: true,
});
</script>

<template>
    <div v-show="message">
        <p :id="messageId" class="text-sm text-destructive dark:text-red-500">
            {{ message }}
        </p>
    </div>
</template>
