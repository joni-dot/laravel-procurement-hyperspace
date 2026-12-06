<script setup lang="ts">
import { Head } from '@inertiajs/vue3';
import ShowProjectHistoryController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ShowProjectHistoryController';
import AuditHistory from '@/components/audit/AuditHistory.vue';
import Heading from '@/components/Heading.vue';
import ProjectLayout from '@/components/ppr/projects/ProjectLayout.vue';
import { trans } from '@/lib/i18n';
import { projectBreadcrumbs } from '@/lib/ppr/projectBreadcrumbs';
import type { AuditHistoryEntry, CursorPaginated } from '@/types';
import type { ProjectHeader } from '@/types/ppr';

defineOptions({
    layout: (props: { project: ProjectHeader }) =>
        projectBreadcrumbs(props.project, {
            title: trans('History'),
            href: ShowProjectHistoryController({ project: props.project.id }),
        }),
});

defineProps<{
    project: ProjectHeader;
    history: CursorPaginated<AuditHistoryEntry>;
}>();
</script>

<template>
    <Head :title="$t('History')" />

    <ProjectLayout :project="project">
        <section class="max-w-4xl space-y-4">
            <Heading
                variant="small"
                :title="$t('History')"
                :description="
                    $t(
                        'Every change to this project, its packages and their suppliers, newest first.',
                    )
                "
            />

            <AuditHistory :history="history" />
        </section>
    </ProjectLayout>
</template>
