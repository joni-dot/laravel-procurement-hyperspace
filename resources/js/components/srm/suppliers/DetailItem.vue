<script setup lang="ts">
defineProps<{
    label: string;
    value?: string | null;
}>();
</script>

<template>
    <!-- min-w-0 and wrap-break-word keep a long word or link inside the grid's column. -->
    <div class="min-w-0 space-y-1">
        <dt class="text-sm text-muted-foreground">{{ label }}</dt>
        <dd class="text-sm wrap-break-word">
            <slot>{{ value || '—' }}</slot>
        </dd>
    </div>
</template>
