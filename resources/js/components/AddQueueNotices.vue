<script setup lang="ts">
import InputError from '@/components/InputError.vue';
import type { AddedNotice, Refusal } from '@/composables/useAddQueue';

/** What a one-line add form (useAddQueue) has to say: that the last name was added, or which it couldn't add. */
defineProps<{
    /** For the box's aria-describedby, so the reason is read when the box is reached again. */
    id: string;
    refusals: Refusal[];
    stopped: boolean;
    waitingLabels: string[];
    added?: AddedNotice | null;
}>();
</script>

<template>
    <!-- Both regions are always there, so screen readers announce what appears in them. -->
    <div>
        <!-- Apart from the box's description below, which should hold only what needs correcting. -->
        <div aria-live="polite">
            <!-- Keyed, so a second added line, even one reading the same, is a new line that is announced again. -->
            <p
                v-if="added"
                :key="added.id"
                class="text-sm text-muted-foreground"
                data-test="add-queue-added"
            >
                {{ added.message }}
            </p>
        </div>
        <div :id="id" aria-live="polite" class="space-y-1">
            <template v-for="(refusal, index) in refusals" :key="index">
                <!-- A name back in the box needs only the reason; any other is named, as it is no longer on screen. -->
                <InputError
                    :message="
                        refusal.takenBack
                            ? refusal.reason
                            : $t(':name was not added: :reason', {
                                  name: refusal.label,
                                  reason: refusal.reason,
                              })
                    "
                />
            </template>
            <p
                v-if="stopped && waitingLabels.length > 0"
                class="text-sm text-muted-foreground"
                data-test="add-queue-waiting"
            >
                {{
                    $t(
                        'No answer came for: :names. They may have been added already: check the list before pressing Enter to send them again.',
                        {
                            names: waitingLabels.join(', '),
                        },
                    )
                }}
            </p>
        </div>
    </div>
</template>
