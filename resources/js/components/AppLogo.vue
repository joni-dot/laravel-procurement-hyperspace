<script setup lang="ts">
import { usePage } from '@inertiajs/vue3';
import AppLogoIcon from '@/components/AppLogoIcon.vue';

const name = usePage().props.name;
</script>

<template>
    <!--
        In a wrapper the size of a company's square (CompanySwitcher), because the sidebar button draws an icon
        that is its direct child at 16 px.
    -->
    <div class="flex aspect-square size-8 shrink-0 items-center justify-center">
        <AppLogoIcon class="size-8 text-sidebar-primary" />
    </div>
    <div class="ml-1 grid flex-1 text-left text-sm">
        <span class="mb-0.5 truncate leading-tight font-semibold">{{
            name
        }}</span>
    </div>
</template>
