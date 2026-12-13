<script setup lang="ts">
import { TriangleAlert } from '@lucide/vue';
import { Form } from '@inertiajs/vue3';
import { ref } from 'vue';
import ApiClientController from '@/actions/App/Http/Controllers/Admin/ApiClientController';
import FormField from '@/components/FormField.vue';
import ApiScopeRecordsPicker from '@/components/api-clients/ApiScopeRecordsPicker.vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import {
    Dialog,
    DialogClose,
    DialogContent,
    DialogDescription,
    DialogFooter,
    DialogHeader,
    DialogTitle,
} from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { NativeSelect } from '@/components/ui/native-select';
import { Spinner } from '@/components/ui/spinner';
import type { ApiClientRow, ApiScopeOption } from '@/types';

const props = defineProps<{
    apiClient?: ApiClientRow;
    scopes: ApiScopeOption[];
    responsibleUsers: { id: number; name: string }[];
}>();

const isOpen = defineModel<boolean>('open', { required: true });

const responsibleUserId = ref(props.apiClient?.responsible_user_id ?? '');

const action = props.apiClient
    ? ApiClientController.update.form({ apiClient: props.apiClient.id })
    : ApiClientController.store.form();

const ticked = ref<Record<string, boolean>>(
    Object.fromEntries(
        props.scopes.map((scope) => [
            scope.value,
            props.apiClient?.scopes.includes(scope.value) ?? false,
        ]),
    ),
);

const scopeLabels = Object.fromEntries(
    props.scopes.map((scope) => [scope.value, scope.label]),
);

/**
 * Ticks or unticks a scope, keeping every ticked scope's required scopes (ApiScopeOption.requires) ticked: ticking
 * one ticks what it needs, and unticking one unticks what needs it. The server refuses anything else.
 */
function setTicked(value: string, on: boolean): void {
    if ((ticked.value[value] ?? false) === on) {
        return;
    }

    ticked.value[value] = on;

    for (const scope of props.scopes) {
        if (on && scope.value === value) {
            scope.requires.forEach((required) => setTicked(required, true));
        } else if (!on && scope.requires.includes(value)) {
            setTicked(scope.value, false);
        }
    }
}

function requiredLabels(scope: ApiScopeOption): string {
    return scope.requires
        .map((required) => scopeLabels[required] ?? required)
        .join(', ');
}

// Kept while a scope is unticked, so ticking it again brings its picks back; only a ticked scope sends them.
const picked = ref<Record<string, number[]>>(
    Object.fromEntries(
        props.scopes.flatMap((scope) =>
            scope.records
                ? [
                      [
                          scope.records.key,
                          [
                              ...(props.apiClient?.records[scope.records.key] ??
                                  []),
                          ],
                      ],
                  ]
                : [],
        ),
    ),
);

/** The list's own error, or the first one about a single pick (such as "records.projects.3"). */
function recordsError(
    errors: Record<string, string>,
    key: string,
): string | undefined {
    const field = `records.${key}`;

    return (
        errors[field] ??
        Object.entries(errors).find(([name]) =>
            name.startsWith(`${field}.`),
        )?.[1]
    );
}
</script>

<template>
    <Dialog v-model:open="isOpen">
        <!-- Picking records makes the form taller than a small screen, so it scrolls inside the dialog. -->
        <DialogContent>
            <Form
                v-bind="action"
                :options="{ preserveScroll: true }"
                @success="isOpen = false"
                class="space-y-6"
                v-slot="{ errors, processing, clearErrors }"
            >
                <DialogHeader>
                    <DialogTitle>
                        {{
                            apiClient
                                ? $t('Edit API client')
                                : $t('Add API client')
                        }}
                    </DialogTitle>
                    <DialogDescription>
                        {{
                            $t(
                                'A system that reads company data on its own, such as an ERP or reporting tool. Tick what it may read, and whether it may add and change suppliers.',
                            )
                        }}
                    </DialogDescription>
                </DialogHeader>

                <FormField
                    id="api-client-name"
                    :label="$t('Name')"
                    :hint="$t('Which system this is, e.g. ERP integration')"
                    :error="errors.name"
                >
                    <Input
                        id="api-client-name"
                        name="name"
                        :default-value="apiClient?.name"
                        required
                        maxlength="100"
                        autocomplete="off"
                    />
                </FormField>

                <fieldset class="space-y-3">
                    <legend class="text-sm font-medium">
                        {{ $t('Access') }}
                    </legend>
                    <div
                        v-for="scope in scopes"
                        :key="scope.value"
                        class="space-y-1"
                    >
                        <Label class="flex items-center gap-2 font-normal">
                            <Checkbox
                                :model-value="ticked[scope.value]"
                                name="scopes[]"
                                :value="scope.value"
                                @update:model-value="
                                    setTicked(scope.value, $event === true);
                                    clearErrors('scopes');
                                "
                            />
                            {{ scope.label }}
                        </Label>
                        <p class="pl-6 text-sm text-muted-foreground">
                            {{ scope.description }}
                        </p>
                        <p
                            v-if="scope.requires.length > 0"
                            class="pl-6 text-sm text-muted-foreground"
                            data-test="api-scope-requires"
                        >
                            {{
                                $t('Needs :scopes.', {
                                    scopes: requiredLabels(scope),
                                })
                            }}
                        </p>
                        <p
                            v-if="scope.restricted"
                            class="flex items-start gap-1.5 pl-6 text-sm text-amber-700 dark:text-amber-400"
                        >
                            <TriangleAlert
                                class="mt-0.5 size-4 shrink-0"
                                aria-hidden="true"
                            />
                            {{
                                $t(
                                    'Restricted data: in the app, only buyers and admins see it.',
                                )
                            }}
                        </p>
                        <ApiScopeRecordsPicker
                            v-if="scope.records && ticked[scope.value]"
                            v-model="picked[scope.records.key]"
                            :records="scope.records"
                            :error="recordsError(errors, scope.records.key)"
                            class="mt-2 ml-6"
                        />
                    </div>
                    <InputError :message="errors.scopes" />
                </fieldset>

                <FormField
                    id="api-client-responsible"
                    :label="$t('Responsible person')"
                    :hint="$t('Who to ask about this integration')"
                    :error="errors.responsible_user_id"
                >
                    <NativeSelect
                        id="api-client-responsible"
                        v-model="responsibleUserId"
                        name="responsible_user_id"
                        required
                    >
                        <option value="" disabled>
                            {{ $t('Choose a person') }}
                        </option>
                        <option
                            v-for="user in responsibleUsers"
                            :key="user.id"
                            :value="user.id"
                        >
                            {{ user.name }}
                        </option>
                    </NativeSelect>
                </FormField>

                <DialogFooter class="gap-2">
                    <DialogClose as-child>
                        <Button type="button" variant="secondary">
                            {{ $t('Cancel') }}
                        </Button>
                    </DialogClose>
                    <Button type="submit" :disabled="processing">
                        <Spinner v-if="processing" />
                        {{ $t('Save') }}
                    </Button>
                </DialogFooter>
            </Form>
        </DialogContent>
    </Dialog>
</template>
