<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { useVueSonner } from 'vue-sonner';
import { useSidebar } from '@/components/ui/sidebar';
import { Toaster } from '@/components/ui/sonner';

// Centred over the page, not the window, where the messages covered the sidebar's own buttons on a tablet.
// Follows the sidebar's state rather than a window width, so both always switch at the same width.
const { isMobile, openMobile, state } = useSidebar();

// A message that was there before the phone's side menu opened lies under it: over it, the message covered half of
// the company switcher. One that arrives while the menu is open shows over it, or it would go away unseen.
const { activeToasts } = useVueSonner();
const isUnderSideMenu = ref(false);
watch(openMobile, (isOpen) => (isUnderSideMenu.value = isOpen));
watch(
    () => activeToasts.value.length,
    (now, before) => {
        if (now > before) {
            isUnderSideMenu.value = false;
        }
    },
);

const place = computed(() => {
    if (isMobile.value) {
        return isUnderSideMenu.value ? 'under-side-menu z-40!' : undefined;
    }

    return state.value === 'collapsed'
        ? 'left-[calc(50%+(var(--sidebar-width-icon)+1rem)/2)]!'
        : 'left-[calc(50%+var(--sidebar-width)/2)]!';
});
</script>

<template>
    <Toaster :class="place" />
</template>
