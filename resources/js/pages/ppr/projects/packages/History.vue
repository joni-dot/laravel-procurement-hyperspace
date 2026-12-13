<script setup lang="ts">
import { Head, Link } from '@inertiajs/vue3';
import { ArrowLeft } from '@lucide/vue';
import PackageController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/PackageController';
import ShowPackageHistoryController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ShowPackageHistoryController';
import AuditHistory from '@/components/audit/AuditHistory.vue';
import Heading from '@/components/Heading.vue';
import ProjectLayout from '@/components/ppr/projects/ProjectLayout.vue';
import { Button } from '@/components/ui/button';
import { trans } from '@/lib/i18n';
import { projectBreadcrumbs } from '@/lib/ppr/projectBreadcrumbs';
import type { AuditHistoryEntry, CursorPaginated } from '@/types';
import type { PackageLink, ProjectHeader } from '@/types/ppr';

defineOptions({
    layout: (props: { project: ProjectHeader; package: PackageLink }) => {
        const { breadcrumbs } = projectBreadcrumbs(props.project, {
            title: trans('Packages'),
            href: PackageController.index({ project: props.project.id }),
        });
        const ids = { project: props.project.id, package: props.package.id };

        return {
            breadcrumbs: [
                ...breadcrumbs,
                {
                    title: props.package.number,
                    href: PackageController.show(ids),
                },
                {
                    title: trans('History'),
                    href: ShowPackageHistoryController(ids),
                },
            ],
        };
    },
});

defineProps<{
    project: ProjectHeader;
    package: PackageLink;
    history: CursorPaginated<AuditHistoryEntry>;
}>();
</script>

<template>
    <Head :title="`${package.number} ${$t('History')}`" />

    <ProjectLayout :project="project" page-has-own-title>
        <section class="max-w-4xl space-y-4">
            <div class="flex flex-wrap items-start justify-between gap-4">
                <div class="space-y-1">
                    <p class="font-mono text-sm text-muted-foreground">
                        {{ package.number }}
                    </p>
                    <Heading
                        variant="small"
                        as="h1"
                        :title="package.title"
                        :description="
                            $t(
                                'Every change to this package, its dates and its suppliers, newest first.',
                            )
                        "
                        class="mb-0"
                    />
                </div>
                <Button variant="outline" as-child>
                    <Link
                        :href="
                            PackageController.show({
                                project: project.id,
                                package: package.id,
                            })
                        "
                    >
                        <ArrowLeft />
                        {{ $t('Back to the package') }}
                    </Link>
                </Button>
            </div>

            <AuditHistory :history="history" />
        </section>
    </ProjectLayout>
</template>
