<script setup lang="ts">
import { Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import AppLogoIcon from '@/components/AppLogoIcon.vue';
import { Toaster } from '@/components/ui/sonner';
import { builtInAppName } from '@/lib/appName';
import { home } from '@/routes';

defineProps<{
    title?: string;
    description?: string;
}>();

const page = usePage();
// Error pages for guests and server faults carry no shared data, so the name the app was built with stands in.
const productName = computed(() => page.props.name || builtInAppName);
</script>

<template>
    <div
        class="flex min-h-svh flex-col items-center justify-center gap-6 bg-background p-6 md:p-10"
    >
        <main class="w-full max-w-sm">
            <div class="flex flex-col gap-8">
                <div class="flex flex-col items-center gap-4">
                    <Link
                        :href="home()"
                        class="flex flex-col items-center gap-2 font-medium"
                    >
                        <div
                            class="mb-1 flex h-9 w-9 items-center justify-center rounded-md"
                        >
                            <AppLogoIcon
                                class="size-9 fill-current text-[var(--foreground)] dark:text-white"
                            />
                        </div>
                        <span class="text-sm font-semibold">{{
                            productName
                        }}</span>
                    </Link>
                    <div class="space-y-2 text-center">
                        <h1 class="text-xl font-medium">{{ title }}</h1>
                        <p class="text-center text-sm text-muted-foreground">
                            {{ description }}
                        </p>
                    </div>
                </div>
                <slot />
            </div>
        </main>
        <footer>
            <a
                :href="page.props.sourceCodeUrl"
                target="_blank"
                rel="noopener noreferrer"
                class="text-xs text-muted-foreground underline-offset-4 hover:underline"
            >
                {{ $t('Source code') }}
            </a>
        </footer>
        <!-- Messages for a sign-in form sent from a page that expired meanwhile, for example. -->
        <Toaster />
    </div>
</template>
