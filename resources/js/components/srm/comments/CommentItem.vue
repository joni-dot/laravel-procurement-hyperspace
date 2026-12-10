<script setup lang="ts">
import { Form } from '@inertiajs/vue3';
import { Pencil, Trash2 } from '@lucide/vue';
import { nextTick, ref, useTemplateRef } from 'vue';
import CommentController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/CommentController';
import InputError from '@/components/InputError.vue';
import { Bubble, BubbleContent } from '@/components/ui/bubble';
import { Button } from '@/components/ui/button';
import { Spinner } from '@/components/ui/spinner';
import { Textarea } from '@/components/ui/textarea';
import { formatDateTime } from '@/lib/format';
import type { Comment } from '@/types/srm';

const props = defineProps<{
    supplierId: number;
    comment: Comment;
}>();

defineEmits<{ delete: [] }>();

const isEditing = ref(false);
const draft = ref(props.comment.body);
const editButton = useTemplateRef<InstanceType<typeof Button>>('editButton');
const draftBox = useTemplateRef<InstanceType<typeof Textarea>>('draftBox');

function startEditing(): void {
    draft.value = props.comment.body;
    isEditing.value = true;
}

// The edit button is drawn again when editing ends, so focus goes to the new one and never falls to the page.
async function stopEditing(): Promise<void> {
    isEditing.value = false;
    await nextTick();
    (editButton.value?.$el as HTMLElement | undefined)?.focus();
}

// The Save button is disabled while saving, which drops focus; a refused save puts it back on the text to fix.
function focusDraft(): void {
    (draftBox.value?.$el as HTMLElement | undefined)?.focus();
}
</script>

<template>
    <li
        class="flex flex-col gap-1 text-sm"
        :class="comment.is_mine ? 'items-end' : 'items-start'"
    >
        <div class="flex items-center gap-2">
            <p>
                <span class="font-medium">{{
                    comment.is_mine ? $t('You') : comment.author
                }}</span>
                <span class="text-muted-foreground">
                    ·
                    <time :datetime="comment.created_at">{{
                        formatDateTime(comment.created_at)
                    }}</time>
                    <template v-if="comment.edited_at">
                        · {{ $t('edited') }}</template
                    >
                </span>
            </p>

            <div v-if="!isEditing" class="flex gap-1">
                <Button
                    v-if="comment.can.update"
                    ref="editButton"
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="$t('Edit comment')"
                    @click="startEditing"
                >
                    <Pencil />
                </Button>
                <Button
                    v-if="comment.can.delete"
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="$t('Delete comment')"
                    @click="$emit('delete')"
                >
                    <Trash2 />
                </Button>
            </div>
        </div>

        <Form
            v-if="isEditing"
            v-bind="
                CommentController.update.form({
                    supplier: supplierId,
                    comment: comment.id,
                })
            "
            :options="{ preserveScroll: true }"
            class="w-full max-w-[80%] space-y-2"
            @success="stopEditing"
            @error="focusDraft"
            v-slot="{ errors, processing }"
        >
            <Textarea
                :id="`comment-${comment.id}-body`"
                ref="draftBox"
                v-model="draft"
                v-focus
                name="body"
                :aria-label="$t('Comment')"
                rows="3"
                maxlength="5000"
                required
                @keydown.esc="stopEditing"
            />
            <InputError
                :message="errors.body"
                :field="`comment-${comment.id}-body`"
            />
            <div class="flex gap-2" :class="{ 'justify-end': comment.is_mine }">
                <Button type="submit" size="sm" :disabled="processing">
                    <Spinner v-if="processing" />
                    {{ $t('Save') }}
                </Button>
                <Button
                    type="button"
                    size="sm"
                    variant="secondary"
                    @click="stopEditing"
                >
                    {{ $t('Cancel') }}
                </Button>
            </div>
        </Form>
        <Bubble
            v-else
            :variant="comment.is_mine ? 'default' : 'muted'"
            :align="comment.is_mine ? 'end' : 'start'"
        >
            <BubbleContent as="p" class="whitespace-pre-line">{{
                comment.body
            }}</BubbleContent>
        </Bubble>
    </li>
</template>
