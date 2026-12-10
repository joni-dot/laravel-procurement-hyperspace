<script setup lang="ts">
import { Link } from '@inertiajs/vue3';
import {
    Breadcrumb,
    BreadcrumbItem,
    BreadcrumbLink,
    BreadcrumbList,
    BreadcrumbPage,
    BreadcrumbSeparator,
} from '@/components/ui/breadcrumb';
import type { BreadcrumbItem as BreadcrumbItemType } from '@/types';

type Props = {
    breadcrumbs: BreadcrumbItemType[];
};

const props = defineProps<Props>();

/**
 * The first part (where you are, such as Projects) and the last (this page) give way last; the parts
 * between shrink first, though never past a few letters.
 */
function itemClass(index: number): string {
    const isFirst = index === 0;
    const isLast = index === props.breadcrumbs.length - 1;

    return isFirst || isLast ? 'min-w-0' : 'min-w-10 shrink-[100]';
}
</script>

<template>
    <!-- One line on every screen, so it never grows past the header: a part that doesn't fit is cut with
         an ellipsis (the middle ones first) and shows in full as its tooltip and to screen readers. -->
    <Breadcrumb class="min-w-0">
        <BreadcrumbList class="flex-nowrap">
            <template v-for="(item, index) in breadcrumbs" :key="index">
                <BreadcrumbItem :class="itemClass(index)">
                    <template v-if="index === breadcrumbs.length - 1">
                        <BreadcrumbPage class="truncate" :title="item.title">{{
                            item.title
                        }}</BreadcrumbPage>
                    </template>
                    <template v-else>
                        <BreadcrumbLink as-child>
                            <Link
                                :href="item.href"
                                class="truncate"
                                :title="item.title"
                                >{{ item.title }}</Link
                            >
                        </BreadcrumbLink>
                    </template>
                </BreadcrumbItem>
                <BreadcrumbSeparator
                    v-if="index !== breadcrumbs.length - 1"
                    class="shrink-0"
                />
            </template>
        </BreadcrumbList>
    </Breadcrumb>
</template>
