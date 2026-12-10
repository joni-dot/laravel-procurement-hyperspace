<script setup lang="ts">
import { Head, Link, usePage } from '@inertiajs/vue3';
import { computed } from 'vue';
import Heading from '@/components/Heading.vue';
import { Button } from '@/components/ui/button';
import { errorPageText } from '@/lib/errorPages';
import { home } from '@/routes';

/**
 * A page that can't be shown (App\Http\Responses\ErrorAnswers). Someone signed in gets it inside the app's
 * layout with their menu (app.ts); guests and server faults, which have no shared data, get the simple layout.
 */
defineOptions({
    // The simple layout shows these as its heading; the app's layout has its own.
    layout: (props: { status: number }) => errorPageText(props.status),
});

const props = defineProps<{
    status: number;
}>();

const page = usePage();
const signedIn = computed(() => Boolean(page.props.auth?.user));
const text = computed(() => errorPageText(props.status));
</script>

<template>
    <Head :title="text.title" />

    <div v-if="signedIn" class="flex flex-col gap-4 p-4">
        <Heading
            :title="text.title"
            :description="text.description"
            class="mb-0"
        />
        <div>
            <Button as-child variant="outline">
                <Link :href="home()" data-test="error-way-on">
                    {{ $t('Go to the start page') }}
                </Link>
            </Button>
        </div>
    </div>

    <!-- No shared data: a full page load, so the start page is drawn afresh after a fault. -->
    <div v-else class="flex justify-center">
        <Button as-child variant="outline">
            <a href="/" data-test="error-way-on">
                {{ $t('Go to the start page') }}
            </a>
        </Button>
    </div>
</template>
