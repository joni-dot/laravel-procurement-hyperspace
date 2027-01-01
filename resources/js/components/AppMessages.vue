<script setup lang="ts">
import { computed } from 'vue';
import { useSidebar } from '@/components/ui/sidebar';
import { Toaster } from '@/components/ui/sonner';

// Centred over the page, not the window, where the messages covered the sidebar's own buttons on a tablet.
// Follows the sidebar's state rather than a window width, so both always switch at the same width.
const { isMobile, state } = useSidebar();

const besideSidebar = computed(() => {
    if (isMobile.value) {
        return undefined;
    }

    return state.value === 'collapsed'
        ? 'left-[calc(50%+(var(--sidebar-width-icon)+1rem)/2)]!'
        : 'left-[calc(50%+var(--sidebar-width)/2)]!';
});
</script>

<template>
    <Toaster :class="besideSidebar" />
</template>
