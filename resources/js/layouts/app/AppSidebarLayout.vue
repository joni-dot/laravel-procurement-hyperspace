<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import { computed, useTemplateRef } from 'vue';
import AppContent from '@/components/AppContent.vue';
import AppMessages from '@/components/AppMessages.vue';
import AppShell from '@/components/AppShell.vue';
import AppSidebar from '@/components/AppSidebar.vue';
import AppSidebarHeader from '@/components/AppSidebarHeader.vue';
import { useNavigationState } from '@/composables/useNavigationState';
import type { BreadcrumbItem } from '@/types';

type Props = {
    breadcrumbs?: BreadcrumbItem[];
};

withDefaults(defineProps<Props>(), {
    breadcrumbs: () => [],
});

const { isSlow } = useNavigationState();
const page = usePage();
const isDemoCompany = computed(() => page.props.company?.is_demo === true);

const content = useTemplateRef<HTMLElement>('content');

// Handled here rather than by the browser, so the address gets no #fragment and Back still leaves the page.
// The page is focusable only while it has focus, so a click on its text doesn't focus all of it.
function skipToContent(): void {
    const target = content.value;

    if (!target) {
        return;
    }

    target.setAttribute('tabindex', '-1');
    target.addEventListener('blur', () => target.removeAttribute('tabindex'), {
        once: true,
    });
    target.focus();
}
</script>

<template>
    <AppShell variant="sidebar">
        <!-- The first thing the keyboard reaches: past the menu to the page itself. Shown only while focused. -->
        <a
            href="#main-content"
            class="fixed top-2 left-2 z-50 -translate-y-[200%] rounded-md bg-background px-4 py-2 text-sm font-medium shadow-md ring-2 ring-ring outline-none focus:translate-y-0"
            @click.prevent="skipToContent"
        >
            {{ $t('Skip to content') }}
        </a>
        <AppSidebar />
        <AppContent variant="sidebar" class="min-w-0 overflow-x-clip">
            <AppSidebarHeader :breadcrumbs="breadcrumbs" />
            <p
                v-if="isDemoCompany"
                class="border-b border-sidebar-border/70 bg-muted/60 px-4 py-1.5 text-center text-xs text-muted-foreground"
                data-test="demo-notice"
            >
                {{ $t('Demo company: the data is made up.') }}
            </p>
            <!--
                The header stays usable while a page loads, so the sidebar toggle and notifications still work.
                Each new page's top element is created afresh, so the fade-in on the direct children plays once
                per page change, but not when filters, deferred data or form errors update the same page.
            -->
            <div
                id="main-content"
                ref="content"
                data-test="page-content"
                class="flex min-w-0 flex-1 flex-col outline-none motion-safe:transition-opacity motion-safe:duration-150 motion-safe:*:animate-page-fade-in"
                :class="{ 'opacity-60': isSlow }"
                :inert="isSlow"
                :aria-busy="isSlow ? 'true' : undefined"
            >
                <slot />
            </div>
        </AppContent>
        <AppMessages />
    </AppShell>
</template>
