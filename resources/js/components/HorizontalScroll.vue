<script setup lang="ts">
import { computed, useTemplateRef } from 'vue';
import type { HTMLAttributes } from 'vue';
import { useHorizontalOverflow } from '@/composables/useHorizontalOverflow';
import { cn } from '@/lib/utils';

/**
 * A box that scrolls sideways when its content is too wide (a table on a phone, the project tabs),
 * and shows it: the edge with content out of view fades out. While it scrolls, the box can also be
 * reached with the keyboard (Tab, then the arrow keys) and is a named region for screen readers,
 * unless its content has links or buttons of its own to reach it with (`focusable: false`).
 */
const props = withDefaults(
    defineProps<{
        /** What the box holds, for screen readers; needed when it can be focused. */
        label?: string;
        focusable?: boolean;
        /** Classes for the element that scrolls, such as a size container. */
        scrollerClass?: HTMLAttributes['class'];
        /** The outer element, such as `nav` for tabs. */
        as?: string;
    }>(),
    {
        label: undefined,
        focusable: true,
        scrollerClass: undefined,
        as: 'div',
    },
);

const scroller = useTemplateRef<HTMLElement>('scroller');
const { overflows, hiddenBefore, hiddenAfter } =
    useHorizontalOverflow(scroller);

const reachable = computed(() => props.focusable && overflows.value);

const hintClass =
    'pointer-events-none absolute inset-y-0 w-10 from-background to-transparent transition-opacity duration-200 motion-reduce:transition-none';
</script>

<template>
    <!-- Clips without becoming a scroll box itself, so sticky parts inside still stick. -->
    <component
        :is="as"
        data-slot="horizontal-scroll"
        class="relative overflow-clip"
    >
        <!-- scroll-px-10: a field scrolled into view (focus, a refused save) stays clear of the edges' fade. -->
        <div
            ref="scroller"
            :class="
                cn(
                    'scroll-px-10 overflow-x-auto focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-ring',
                    scrollerClass,
                )
            "
            :tabindex="reachable ? 0 : undefined"
            :role="reachable ? 'region' : undefined"
            :aria-label="reachable ? label : undefined"
            :data-overflows="overflows ? '' : undefined"
        >
            <slot />
        </div>
        <div
            aria-hidden="true"
            data-scroll-hint="start"
            :data-state="hiddenBefore ? 'shown' : 'hidden'"
            :class="
                cn(
                    hintClass,
                    'left-0 bg-linear-to-r',
                    hiddenBefore ? 'opacity-100' : 'opacity-0',
                )
            "
        />
        <div
            aria-hidden="true"
            data-scroll-hint="end"
            :data-state="hiddenAfter ? 'shown' : 'hidden'"
            :class="
                cn(
                    hintClass,
                    'right-0 bg-linear-to-l',
                    hiddenAfter ? 'opacity-100' : 'opacity-0',
                )
            "
        />
    </component>
</template>
