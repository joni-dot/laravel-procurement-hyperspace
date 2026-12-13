<script setup lang="ts">
import { Plus, X } from '@lucide/vue';
import { nextTick } from 'vue';
import InputError from '@/components/InputError.vue';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';

const MAX_REMINDERS = 5;

const FIRST_REMINDER_DAYS = 7;

const props = defineProps<{
    /** Starts each box's id ("<id>-1", "<id>-2"), which ties the box's own error to it. */
    id: string;
    disabled?: boolean;
    unitLabel?: string;
    /** Each box's spoken name; certificates' "Reminder 1, days before expiry" by default. */
    boxLabel?: (number: number) => string;
    /** The form's errors; each box shows its own ("reminder_days.1"). */
    errors?: Record<string, string>;
}>();

const emit = defineEmits<{
    // The boxes after it moved up, so errors saved for them no longer match: the form clears them.
    removed: [];
}>();

// Strings as typed: the server reads them, so "2,5" is refused instead of becoming 2.
const days = defineModel<(number | string)[]>({ required: true });

function boxId(index: number): string {
    return `${props.id}-${index + 1}`;
}

function boxError(index: number): string | undefined {
    return props.errors?.[`reminder_days.${index}`];
}

/**
 * A first reminder gets a usual lead time. A further one starts empty with focus in it: any number put there
 * would be a guess, and repeating one already in the list would only be refused on save.
 */
async function addReminder(): Promise<void> {
    days.value = [
        ...days.value,
        days.value.length === 0 ? FIRST_REMINDER_DAYS : '',
    ];

    await nextTick();
    document.getElementById(boxId(days.value.length - 1))?.focus();
}

function removeReminder(index: number): void {
    days.value = days.value.filter((_, position) => position !== index);
    emit('removed');
}
</script>

<template>
    <div class="space-y-2">
        <div v-for="(_, index) in days" :key="index" class="space-y-1">
            <div class="flex items-center gap-2">
                <Input
                    :id="boxId(index)"
                    v-model="days[index]"
                    name="reminder_days[]"
                    type="text"
                    inputmode="numeric"
                    required
                    class="w-24"
                    :disabled="disabled"
                    :aria-label="
                        boxLabel
                            ? boxLabel(index + 1)
                            : $t('Reminder :number, days before expiry', {
                                  number: index + 1,
                              })
                    "
                />
                <span class="text-sm text-muted-foreground">{{
                    unitLabel ?? $t('days before expiry')
                }}</span>
                <Button
                    type="button"
                    variant="ghost"
                    size="icon-sm"
                    :disabled="disabled"
                    :aria-label="
                        $t('Remove reminder :number', { number: index + 1 })
                    "
                    @click="removeReminder(index)"
                >
                    <X />
                </Button>
            </div>
            <InputError :message="boxError(index)" :field="boxId(index)" />
        </div>
        <Button
            v-if="days.length < MAX_REMINDERS"
            type="button"
            variant="outline"
            size="sm"
            :disabled="disabled"
            @click="addReminder"
        >
            <Plus /> {{ $t('Add reminder') }}
        </Button>
    </div>
</template>
