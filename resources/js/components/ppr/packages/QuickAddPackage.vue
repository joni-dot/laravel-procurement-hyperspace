<script setup lang="ts">
import { useForm } from '@inertiajs/vue3';
import { Plus } from '@lucide/vue';
import { onMounted, useTemplateRef, watch } from 'vue';
import PackageController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/PackageController';
import AddQueueNotices from '@/components/AddQueueNotices.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import { addResultOfVisit, useAddQueue } from '@/composables/useAddQueue';
import type { ProjectCategory } from '@/types/ppr';

/**
 * A one-line form: type a title, press Enter, and the package is added with the next number.
 * The form stays open with the same category, so the next package can be typed right away.
 */
const props = defineProps<{
    projectId: number;
    categories: ProjectCategory[];
    // Add a sub-package under this package instead of a top-level package.
    parent?: { id: number; number: string; categoryId: number | null };
    // Top-level packages need a category when it is part of their number.
    categoryRequired?: boolean;
    autofocus?: boolean;
    // Shows a "Done" button, for a form that opens on request.
    closable?: boolean;
    // The page props to reload after adding; all of them when left out. A deferred prop must be named here,
    // or the page drops it and shows its placeholder until it has loaded again.
    reloadOnly?: string[];
}>();

const emit = defineEmits<{
    close: [];
}>();

const titleInput = useTemplateRef<InstanceType<typeof Input>>('title');

const form = useForm({
    title: '',
    category_id: props.parent ? props.parent.categoryId : null,
    parent_id: props.parent?.id ?? null,
});

const idPrefix = props.parent
    ? `quick-add-${props.parent.id}`
    : 'quick-add-package';

function focusTitle(): void {
    (titleInput.value?.$el as HTMLInputElement | undefined)?.focus();
}

type NewPackage = {
    title: string;
    category_id: number | null;
    parent_id: number | null;
};

const queue = useAddQueue<NewPackage>({
    save: (item, done) => {
        const visit = addResultOfVisit();

        form.transform(() => item).post(
            PackageController.store.url({ project: props.projectId }),
            {
                preserveScroll: true,
                preserveState: true,
                only: props.reloadOnly ?? [],
                onFlash: visit.onFlash,
                onSuccess: visit.onSuccess,
                onError: visit.onError,
                onFinish: () => done(visit.result()),
            },
        );
    },
    label: (item) => item.title,
    takeBack: (item) => {
        if (form.title.trim() !== '') {
            return false;
        }

        form.title = item.title;

        return true;
    },
});
const { waiting, sending, stopped, refusals, added } = queue;

function add(): void {
    // With the category as it is now: it is part of the number, so a later change mustn't reach this title.
    queue.add(
        form.title.trim() === ''
            ? null
            : {
                  title: form.title,
                  category_id: form.category_id,
                  parent_id: form.parent_id,
              },
    );
    form.title = '';
    focusTitle();
}

// Closing while titles still wait would drop them, so the form closes once they are saved.
function close(): void {
    queue.whenSaved(() => emit('close'));
}

// A category removed elsewhere leaves the list when the page reloads its categories (after a refused save), so
// it mustn't stay chosen either: the next title would be refused for it again.
watch(
    () => props.categories,
    (categories) => {
        if (
            form.category_id !== null &&
            !props.parent &&
            !categories.some((category) => category.id === form.category_id)
        ) {
            form.category_id = null;
        }
    },
);

onMounted(() => {
    if (props.autofocus) {
        focusTitle();
    }
});
</script>

<template>
    <form class="grid gap-2" @submit.prevent="add" @keydown.esc="close">
        <div class="flex flex-wrap items-start gap-2">
            <Input
                :id="`${idPrefix}-title`"
                ref="title"
                v-model="form.title"
                maxlength="200"
                :aria-describedby="`${idPrefix}-notices`"
                autocomplete="off"
                :placeholder="
                    parent
                        ? $t('Title of the new sub-package')
                        : $t('Title of the new package')
                "
                :aria-label="
                    parent
                        ? $t('Title of a new sub-package under :number', {
                              number: parent.number,
                          })
                        : $t('Title of the new package')
                "
                :aria-invalid="
                    refusals.some((refusal) => refusal.takenBack)
                        ? true
                        : undefined
                "
                class="min-w-48 flex-1"
            />
            <NativeSelect
                :id="`${idPrefix}-category`"
                v-model="form.category_id"
                :required="!parent && categoryRequired"
                :aria-label="$t('Category')"
                :aria-invalid="form.errors.category_id ? true : undefined"
                class="w-56"
            >
                <option v-if="parent || !categoryRequired" :value="null">
                    {{ $t('No category') }}
                </option>
                <option v-else :value="null" disabled>
                    {{ $t('Choose a category') }}
                </option>
                <option
                    v-for="category in categories"
                    :key="category.id"
                    :value="category.id"
                >
                    {{
                        $t(':code – :name', {
                            code: category.code,
                            name: category.name,
                        })
                    }}
                </option>
            </NativeSelect>
            <!-- Never disabled: that would stop Enter from adding the next title while one saves. -->
            <Button type="submit">
                <Spinner v-if="sending" />
                <Plus v-else />
                {{ parent ? $t('Add sub-package') : $t('Add package') }}
            </Button>
            <Button
                v-if="closable"
                type="button"
                variant="ghost"
                @click="close"
            >
                {{ $t('Done') }}
            </Button>
        </div>
        <AddQueueNotices
            :id="`${idPrefix}-notices`"
            :refusals="refusals"
            :stopped="stopped"
            :added="added"
            :waiting-labels="waiting.map((item) => item.title)"
        />
    </form>
</template>
