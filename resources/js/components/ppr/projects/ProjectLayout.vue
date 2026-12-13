<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import { computed, nextTick, onMounted, useTemplateRef, watch } from 'vue';
import PackageController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/PackageController';
import ProjectController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ProjectController';
import ProjectMemberController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ProjectMemberController';
import ProjectMilestoneController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ProjectMilestoneController';
import ProjectNumberingController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ProjectNumberingController';
import ShowProjectHistoryController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ShowProjectHistoryController';
import Heading from '@/components/Heading.vue';
import HorizontalScroll from '@/components/HorizontalScroll.vue';
import { Spinner } from '@/components/ui/spinner';
import { useCurrentUrl } from '@/composables/useCurrentUrl';
import { trans } from '@/lib/i18n';
import { cn, toUrl } from '@/lib/utils';
import type { NavItem } from '@/types';
import type { ProjectHeader } from '@/types/ppr';

const props = defineProps<{
    project: ProjectHeader;
    // A package's pages have the package as their main heading; the project's name above it is small context.
    pageHasOwnTitle?: boolean;
}>();

const { isCurrentUrl, isCurrentOrParentUrl, isOpeningSlowly } = useCurrentUrl();

type Tab = NavItem & {
    // Stays highlighted on the pages below it, such as a single package.
    includesSubpages?: boolean;
};

const tabs = computed<Tab[]>(() => {
    const { id, can } = props.project;

    const items: { isVisible: boolean; item: Tab }[] = [
        {
            isVisible: true,
            item: {
                title: trans('Overview'),
                href: ProjectController.show({ project: id }),
            },
        },
        {
            isVisible: true,
            item: {
                title: trans('Packages'),
                href: PackageController.index({ project: id }),
                includesSubpages: true,
            },
        },
        {
            isVisible: true,
            item: {
                title: trans('Members'),
                href: ProjectMemberController.index({ project: id }),
            },
        },
        {
            isVisible: can.update,
            item: {
                title: trans('Milestones'),
                href: ProjectMilestoneController.index({ project: id }),
            },
        },
        {
            isVisible: can.update,
            item: {
                title: trans('Numbering'),
                href: ProjectNumberingController.edit({ project: id }),
            },
        },
        {
            isVisible: can.update,
            item: {
                title: trans('Project settings'),
                href: ProjectController.edit({ project: id }),
            },
        },
        {
            isVisible: can.viewHistory,
            item: {
                title: trans('History'),
                href: ShowProjectHistoryController({ project: id }),
            },
        },
    ];

    return items.filter(({ isVisible }) => isVisible).map(({ item }) => item);
});

function isCurrentTab(tab: Tab): boolean {
    return tab.includesSubpages
        ? isCurrentOrParentUrl(tab.href)
        : isCurrentUrl(tab.href);
}

const tabRow = useTemplateRef<HTMLElement>('tabRow');

/** Room for the fade at the edge of the row (HorizontalScroll), so the tab isn't drawn under it. */
const EDGE_FADE = 40;

// On a phone the row scrolls sideways. A page opened from a tab far to the right (History, Project settings)
// starts the row at its beginning, where no tab looks chosen, so the current tab is brought into view.
function showCurrentTab(behavior: ScrollBehavior): void {
    const scroller = tabRow.value?.parentElement;
    const current = tabRow.value?.querySelector<HTMLElement>(
        '[aria-current="page"]',
    );

    if (!scroller || !current) {
        return;
    }

    const row = scroller.getBoundingClientRect();
    const tab = current.getBoundingClientRect();
    const distance =
        tab.left < row.left + EDGE_FADE
            ? tab.left - row.left - EDGE_FADE
            : tab.right > row.right - EDGE_FADE
              ? tab.right - row.right + EDGE_FADE
              : 0;

    if (distance !== 0) {
        scroller.scrollBy({ left: distance, behavior });
    }
}

// At once when the page appears, and again once the web font has loaded and the tabs have their final widths.
// When the tab changes on the same page, it glides there unless motion is reduced.
onMounted(() => {
    showCurrentTab('instant');
    void document.fonts.ready.then(() => showCurrentTab('instant'));
});
watch(
    () => {
        const current = tabs.value.find(isCurrentTab);

        return current ? toUrl(current.href) : null;
    },
    async () => {
        await nextTick();
        showCurrentTab(
            window.matchMedia('(prefers-reduced-motion: reduce)').matches
                ? 'instant'
                : 'smooth',
        );
    },
);
</script>

<template>
    <div class="flex flex-1 flex-col gap-6 p-4">
        <!-- Small and muted, so the page's own title below the tabs reads as the title. -->
        <p
            v-if="pageHasOwnTitle"
            class="flex min-w-0 flex-wrap gap-x-2 text-sm wrap-break-word text-muted-foreground"
            data-test="project-context"
        >
            <span class="min-w-0 font-medium">{{ project.name }}</span>
            <span>{{ project.code }}</span>
        </p>
        <Heading
            v-else
            :title="project.name"
            :description="project.code"
            class="mb-0"
        />

        <!-- The tabs scroll sideways on a phone; the links themselves are what the keyboard reaches. -->
        <HorizontalScroll
            as="nav"
            :aria-label="$t('Project')"
            :focusable="false"
            class="-mb-px border-b"
        >
            <div ref="tabRow" class="flex w-max min-w-full gap-1">
                <Link
                    v-for="tab in tabs"
                    :key="toUrl(tab.href)"
                    :href="tab.href"
                    prefetch
                    :aria-current="isCurrentTab(tab) ? 'page' : undefined"
                    :class="
                        cn(
                            'relative border-b-2 px-3 py-2 text-sm font-medium whitespace-nowrap transition-colors',
                            isCurrentTab(tab)
                                ? 'border-primary text-foreground'
                                : 'border-transparent text-muted-foreground hover:text-foreground',
                        )
                    "
                >
                    {{ tab.title }}
                    <!-- In the tab's padding, so the tabs next to it don't move. -->
                    <Spinner
                        v-if="isOpeningSlowly(tab.href)"
                        class="absolute top-1/2 -right-1 size-3 -translate-y-1/2"
                    />
                </Link>
            </div>
        </HorizontalScroll>

        <slot />
    </div>
</template>
