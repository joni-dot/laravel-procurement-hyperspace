<script setup lang="ts">
import { Plus, Trash2 } from '@lucide/vue';
import { ref } from 'vue';
import RatingController from '@/actions/App/Modules/Srm/Http/Controllers/Suppliers/RatingController';
import ConfirmActionDialog from '@/components/ConfirmActionDialog.vue';
import Heading from '@/components/Heading.vue';
import RatingDialog from '@/components/srm/ratings/RatingDialog.vue';
import { Button } from '@/components/ui/button';
import { formatDate } from '@/lib/format';
import type { RatingCriterion, SupplierRating } from '@/types/srm';

defineProps<{
    supplierId: number;
    latestScore: string | null;
    ratings: SupplierRating[];
    criteria: RatingCriterion[];
    canEdit: boolean;
}>();

const isAdding = ref(false);
const ratingBeingDeleted = ref<SupplierRating | null>(null);
</script>

<template>
    <section class="space-y-4">
        <div class="flex items-center justify-between gap-4">
            <Heading
                variant="small"
                :title="$t('Ratings')"
                :description="
                    latestScore
                        ? $t('Latest overall score: :score out of 5', {
                              score: latestScore,
                          })
                        : undefined
                "
            />
            <Button
                v-if="canEdit && criteria.length > 0"
                variant="outline"
                size="sm"
                @click="isAdding = true"
            >
                <Plus /> {{ $t('Add rating') }}
            </Button>
        </div>

        <p v-if="ratings.length === 0" class="text-sm text-muted-foreground">
            {{ $t('No ratings yet.') }}
        </p>

        <ul v-else class="divide-y rounded-xl border">
            <li
                v-for="rating in ratings"
                :key="rating.id"
                class="flex items-start justify-between gap-4 px-4 py-3 text-sm"
            >
                <div class="min-w-0 space-y-1">
                    <p>
                        <span class="font-medium">{{
                            $t(':score out of 5', {
                                score: rating.overall_score,
                            })
                        }}</span>
                        <span class="text-muted-foreground">
                            · {{ formatDate(rating.rated_on) }}
                            <template v-if="rating.rated_by">
                                · {{ rating.rated_by }}</template
                            >
                        </span>
                    </p>
                    <p class="text-muted-foreground">
                        {{
                            rating.scores
                                .map(
                                    ({ criterion, score }) =>
                                        `${criterion} ${score}`,
                                )
                                .join(', ')
                        }}
                    </p>
                    <p
                        v-if="rating.comment"
                        class="wrap-break-word whitespace-pre-line"
                    >
                        {{ rating.comment }}
                    </p>
                </div>
                <Button
                    v-if="canEdit"
                    variant="ghost"
                    size="icon-sm"
                    :aria-label="
                        $t('Delete rating from :date', {
                            date: formatDate(rating.rated_on),
                        })
                    "
                    @click="ratingBeingDeleted = rating"
                >
                    <Trash2 />
                </Button>
            </li>
        </ul>
    </section>

    <RatingDialog
        v-if="isAdding"
        :supplier-id="supplierId"
        :criteria="criteria"
        :open="true"
        @update:open="isAdding = false"
    />

    <ConfirmActionDialog
        v-if="ratingBeingDeleted"
        :action="
            RatingController.destroy.form({
                supplier: supplierId,
                rating: ratingBeingDeleted.id,
            })
        "
        :title="$t('Delete this rating?')"
        :description="
            $t(
                'It is removed permanently, and the supplier\'s latest score and risk level are updated.',
            )
        "
        :confirm-label="$t('Delete')"
        :open="true"
        @update:open="ratingBeingDeleted = null"
    />
</template>
