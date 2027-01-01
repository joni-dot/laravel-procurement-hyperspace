<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { Trash2 } from '@lucide/vue';
import { computed, ref } from 'vue';
import ProjectMemberController from '@/actions/App/Modules/Ppr/Http/Controllers/Projects/ProjectMemberController';
import ConfirmActionDialog from '@/components/ConfirmActionDialog.vue';
import { DataTable, DataTableColumnMenu } from '@/components/data-table';
import AddMemberDialog from '@/components/ppr/projects/AddMemberDialog.vue';
import ProjectLayout from '@/components/ppr/projects/ProjectLayout.vue';
import { Button } from '@/components/ui/button';
import { NativeSelect } from '@/components/ui/native-select';
import MembershipStatusBadge from '@/components/users/MembershipStatusBadge.vue';
import { useClientSort } from '@/composables/useClientSort';
import { useColumnSettings } from '@/composables/useColumnSettings';
import { trans } from '@/lib/i18n';
import { projectBreadcrumbs } from '@/lib/ppr/projectBreadcrumbs';
import { showMessage } from '@/lib/showMessage';
import type { DataTableColumn } from '@/types';
import type {
    PersonOption,
    ProjectHeader,
    ProjectMember,
    ProjectRole,
    ProjectRoleOption,
} from '@/types/ppr';

defineOptions({
    layout: (props: { project: ProjectHeader }) =>
        projectBreadcrumbs(props.project, {
            title: trans('Members'),
            href: ProjectMemberController.index({ project: props.project.id }),
        }),
});

const props = defineProps<{
    project: ProjectHeader;
    members: ProjectMember[];
    roles: ProjectRoleOption[];
    hiddenColumns: string[];
    userOptions?: PersonOption[];
}>();

const TABLE_KEY = 'ppr.project_members';

const columns = computed<DataTableColumn[]>(() => [
    { key: 'name', label: trans('Name'), sortable: true, hideable: false },
    { key: 'email', label: trans('Email'), sortable: true },
    { key: 'role', label: trans('Role in this project'), sortable: true },
    ...(props.project.can.manageMembers
        ? [
              {
                  key: 'actions',
                  label: trans('Actions'),
                  hideLabel: true,
                  hideable: false,
                  align: 'right' as const,
              },
          ]
        : []),
]);

const { hiddenColumns, toggle: toggleColumn } = useColumnSettings(
    TABLE_KEY,
    props.hiddenColumns,
);

function roleLabel(role: ProjectRole): string {
    return props.roles.find((option) => option.value === role)?.label ?? '';
}

const sorting = useClientSort(() => props.members, {
    name: (member) => member.name,
    email: (member) => member.email,
    role: (member) => roleLabel(member.role),
});

const memberBeingRemoved = ref<ProjectMember | null>(null);

// Redraws the role dropdowns, so a refused change shows the saved role again.
const roleSelectsVersion = ref(0);

function changeRole(member: ProjectMember, role: ProjectRole): void {
    router.patch(
        ProjectMemberController.update.url({
            project: props.project.id,
            member: member.id,
        }),
        { role },
        {
            preserveScroll: true,
            onError: (errors) => {
                if (errors.role) {
                    showMessage({ type: 'error', message: errors.role });
                }

                roleSelectsVersion.value++;
            },
        },
    );
}
</script>

<template>
    <Head :title="$t('Members')" />

    <ProjectLayout :project="project">
        <div class="flex flex-wrap items-center justify-end gap-3">
            <DataTableColumnMenu
                :columns="columns"
                :sort="sorting.sort.value"
                :hidden-columns="hiddenColumns"
                @toggle="toggleColumn"
            />
            <AddMemberDialog
                v-if="project.can.manageMembers"
                :project-id="project.id"
                :roles="roles"
                :user-options="userOptions"
            />
        </div>

        <DataTable
            :columns="columns"
            :rows="sorting.sortedRows.value"
            row-key="id"
            :label="$t('Members')"
            :empty-text="$t('No members yet.')"
            :sort="sorting.sort.value"
            :hidden-columns="hiddenColumns"
            @update:sort="sorting.setSort"
        >
            <template #cell-name="{ row: member }">
                <span class="font-medium">{{ member.name }}</span>
                <MembershipStatusBadge
                    v-if="member.status !== 'active'"
                    :status="member.status"
                    class="ml-2"
                />
            </template>
            <template #cell-role="{ row: member }">
                <NativeSelect
                    v-if="project.can.manageMembers"
                    :key="`${member.id}-${roleSelectsVersion}`"
                    :model-value="member.role"
                    :aria-label="$t('Role of :name', { name: member.name })"
                    class="max-w-48"
                    @update:model-value="
                        changeRole(member, $event as ProjectRole)
                    "
                >
                    <option
                        v-for="option in roles"
                        :key="option.value"
                        :value="option.value"
                    >
                        {{ option.label }}
                    </option>
                </NativeSelect>
                <template v-else>
                    {{ roleLabel(member.role) }}
                </template>
            </template>
            <template #cell-actions="{ row: member }">
                <Button
                    variant="ghost"
                    size="icon"
                    :aria-label="
                        $t('Remove :name from the project', {
                            name: member.name,
                        })
                    "
                    @click="memberBeingRemoved = member"
                >
                    <Trash2 />
                </Button>
            </template>
        </DataTable>
    </ProjectLayout>

    <ConfirmActionDialog
        v-if="memberBeingRemoved"
        :action="
            ProjectMemberController.destroy.form({
                project: project.id,
                member: memberBeingRemoved.id,
            })
        "
        :title="
            $t('Remove :name from the project?', {
                name: memberBeingRemoved.name,
            })
        "
        :description="
            $t(
                'They will no longer see this project, and packages they own or buy will have no owner or buyer. Their user account stays as it is.',
            )
        "
        :confirm-label="$t('Remove')"
        :open="true"
        @update:open="memberBeingRemoved = null"
    />
</template>
