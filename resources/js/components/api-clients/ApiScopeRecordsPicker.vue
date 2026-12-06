<script setup lang="ts">
import { computed, ref, useId } from 'vue';
import InputError from '@/components/InputError.vue';
import { Checkbox } from '@/components/ui/checkbox';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import type { ApiScopeRecords } from '@/types';

const props = defineProps<{
    records: ApiScopeRecords;
    error?: string;
}>();

const picked = defineModel<number[]>({ required: true });

const search = ref('');
const searchId = useId();

const shownOptions = computed(() => {
    const words = search.value.trim().toLocaleLowerCase();

    return words === ''
        ? props.records.options
        : props.records.options.filter((option) =>
              option.label.toLocaleLowerCase().includes(words),
          );
});

function isPicked(id: number): boolean {
    return picked.value.includes(id);
}

function setPicked(id: number, on: boolean | 'indeterminate'): void {
    picked.value =
        on === true
            ? [...picked.value.filter((pickedId) => pickedId !== id), id]
            : picked.value.filter((pickedId) => pickedId !== id);
}
</script>

<template>
    <fieldset class="space-y-2 rounded-md border p-3">
        <legend class="px-1 text-sm font-medium">
            {{ records.label }}
        </legend>

        <!-- The picks are sent from here, so a pick hidden by the search is still saved. -->
        <input
            v-for="id in picked"
            :key="id"
            type="hidden"
            :name="`records[${records.key}][]`"
            :value="id"
        />

        <div class="flex items-center gap-3">
            <Label :for="searchId" class="sr-only">{{ $t('Search') }}</Label>
            <Input
                :id="searchId"
                v-model="search"
                type="search"
                :placeholder="$t('Search')"
                maxlength="255"
                autocomplete="off"
                class="h-8"
                @keydown.enter.prevent
            />
            <p
                class="shrink-0 text-sm text-muted-foreground"
                aria-live="polite"
            >
                {{ $t(':count picked', { count: picked.length }) }}
            </p>
        </div>

        <ul class="max-h-40 space-y-1 overflow-y-auto">
            <li v-for="option in shownOptions" :key="option.id">
                <Label class="flex items-center gap-2 font-normal">
                    <Checkbox
                        :model-value="isPicked(option.id)"
                        @update:model-value="setPicked(option.id, $event)"
                    />
                    {{ option.label }}
                </Label>
            </li>
        </ul>
        <p
            v-if="shownOptions.length === 0"
            class="text-sm text-muted-foreground"
        >
            {{
                records.options.length === 0
                    ? $t('Nothing to pick yet.')
                    : $t('Nothing matches the search.')
            }}
        </p>

        <InputError :message="error" />
    </fieldset>
</template>
