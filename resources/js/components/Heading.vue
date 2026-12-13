<script setup lang="ts">
import type { HTMLAttributes } from 'vue';
import { computed } from 'vue';
import { cn } from '@/lib/utils';

type Props = {
    title: string;
    description?: string;
    variant?: 'default' | 'small';
    /**
     * The element: by default the page's main heading (h1) for the default look and a section's heading (h2)
     * for the small one. A page whose title has the small look passes h1; a name shown only as context, p.
     */
    as?: 'h1' | 'h2' | 'h3' | 'p';
    class?: HTMLAttributes['class'];
};

const props = withDefaults(defineProps<Props>(), {
    variant: 'default',
});

const tag = computed(
    () => props.as ?? (props.variant === 'small' ? 'h2' : 'h1'),
);
</script>

<template>
    <!-- A long name without spaces (a link, say) wraps instead of running out of its card, also in a flex row. -->
    <header
        :class="
            cn(
                'min-w-0 wrap-break-word',
                variant === 'small' ? '' : 'mb-8 space-y-0.5',
                props.class,
            )
        "
    >
        <component
            :is="tag"
            :class="
                variant === 'small'
                    ? 'mb-0.5 text-base font-medium'
                    : 'text-xl font-semibold tracking-tight'
            "
        >
            {{ title }}
        </component>
        <p v-if="description" class="text-sm text-muted-foreground">
            {{ description }}
        </p>
    </header>
</template>
