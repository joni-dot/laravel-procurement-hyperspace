<script setup lang="ts">
import { Head, router } from '@inertiajs/vue3';
import { useDebounceFn } from '@vueuse/core';
import { MoreHorizontal, Search } from '@lucide/vue';
import { computed, ref, watch } from 'vue';
import DeactivateMembershipController from '@/actions/App/Http/Controllers/Admin/DeactivateMembershipController';
import MembershipController from '@/actions/App/Http/Controllers/Admin/MembershipController';
import ReactivateMembershipController from '@/actions/App/Http/Controllers/Admin/ReactivateMembershipController';
import ResendInvitationController from '@/actions/App/Http/Controllers/Admin/ResendInvitationController';
import ConfirmActionDialog from '@/components/ConfirmActionDialog.vue';
import { DataTable, DataTableColumnMenu } from '@/components/data-table';
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '@/components/ui/dropdown-menu';
import { Input } from '@/components/ui/input';
import ChangeRoleDialog from '@/components/users/ChangeRoleDialog.vue';
import InviteUserDialog from '@/components/users/InviteUserDialog.vue';
import MembershipStatusBadge from '@/components/users/MembershipStatusBadge.vue';
import { useColumnSettings } from '@/composables/useColumnSettings';
import type { ReloadCallbacks } from '@/composables/useListReload';
import { useListReload } from '@/composables/useListReload';
import { useServerSort } from '@/composables/useServerSort';
import type {
    DataTableColumn,
    Member,
    Paginated,
    RoleOption,
    TableSort,
} from '@/types';
import { trans } from '@/lib/i18n';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: trans('Users'),
                href: MembershipController.index(),
            },
        ],
    }),
});

const props = defineProps<{
    users: Paginated<Member>;
    filters: { search: string; sort: TableSort };
    roles: RoleOption[];
    hiddenColumns: string[];
}>();

const TABLE_KEY = 'core.members';
const DEFAULT_SORT: TableSort = { column: 'name', direction: 'asc' };

// The status is worked out on the server from several dates, so the list can't be ordered by it.
const columns = computed<DataTableColumn[]>(() => [
    { key: 'name', label: trans('Name'), sortable: true, hideable: false },
    { key: 'email', label: trans('Email'), sortable: true },
    { key: 'role', label: trans('Role'), sortable: true },
    { key: 'status', label: trans('Status') },
    {
        key: 'actions',
        label: trans('Actions'),
        hideLabel: true,
        hideable: false,
        align: 'right',
    },
]);

const { hiddenColumns, toggle: toggleColumn } = useColumnSettings(
    TABLE_KEY,
    props.hiddenColumns,
);

const memberChangingRole = ref<Member | null>(null);
const memberBeingDeactivated = ref<Member | null>(null);

// These dialogs open from a row's action menu, which is gone by then, so a dialog can't give focus back
// by itself. Closing one focuses that row's menu button, so keyboard users keep their place in the list;
// when a save moved the row off this page, the search box instead, so focus never falls to the page.
// The dialog hands focus back in a timer of its own once it is gone (reka-ui's FocusScope); a later
// timer runs after it.
function focusActionsOf(member: Member | null): void {
    if (member) {
        window.setTimeout(() =>
            (
                document.querySelector<HTMLElement>(
                    `[data-member-actions="${member.id}"]`,
                ) ?? document.getElementById('members-search')
            )?.focus(),
        );
    }
}

function closeChangeRole(): void {
    focusActionsOf(memberChangingRole.value);
    memberChangingRole.value = null;
}

function closeDeactivate(): void {
    focusActionsOf(memberBeingDeactivated.value);
    memberBeingDeactivated.value = null;
}

const search = ref(props.filters.search);

function loadList(callbacks: ReloadCallbacks): void {
    router.get(
        MembershipController.index.url(),
        { ...sorting.queryParams(), search: search.value || undefined },
        {
            only: ['users', 'filters'],
            preserveState: true,
            preserveScroll: true,
            replace: true,
            ...callbacks,
        },
    );
}

const list = useListReload(loadList);
const sorting = useServerSort(props.filters.sort, DEFAULT_SORT, list);

watch(
    search,
    useDebounceFn(() => list.reload(), 300),
);

function roleLabel(member: Member): string {
    return props.roles.find((role) => role.value === member.role)?.label ?? '';
}

// Before someone joins, deactivating withdraws their invitation, and the list says so.
function isInvitation(member: Member): boolean {
    return (
        member.status === 'invited' || member.status === 'invitation_expired'
    );
}

function hasActions(member: Member): boolean {
    return Object.values(member.can).some(Boolean);
}

function reactivate(member: Member): void {
    router.post(
        ReactivateMembershipController.url({ membership: member.id }),
        {},
        { preserveScroll: true },
    );
}

function resendInvitation(member: Member): void {
    router.post(
        ResendInvitationController.url({ membership: member.id }),
        {},
        { preserveScroll: true },
    );
}
</script>

<template>
    <Head :title="$t('Users')" />

    <div class="flex flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('Users')"
                :description="
                    $t(
                        'Invite people to this company and decide what they can do here',
                    )
                "
                class="mb-0"
            />
            <InviteUserDialog :roles="roles" />
        </div>

        <div class="flex flex-wrap items-center gap-3">
            <div class="relative w-full max-w-sm">
                <Search
                    class="pointer-events-none absolute top-1/2 left-3 size-4 -translate-y-1/2 text-muted-foreground"
                />
                <Input
                    id="members-search"
                    v-model="search"
                    type="search"
                    :placeholder="$t('Search by name or email')"
                    :aria-label="$t('Search users')"
                    class="pl-9"
                />
            </div>
            <div class="ml-auto">
                <DataTableColumnMenu
                    :columns="columns"
                    :sort="sorting.sort.value"
                    :hidden-columns="hiddenColumns"
                    @toggle="toggleColumn"
                />
            </div>
        </div>

        <DataTable
            :columns="columns"
            :rows="users.data"
            row-key="id"
            :label="$t('Users')"
            :empty-text="$t('No users found.')"
            :sort="sorting.sort.value"
            :loading="list.loading.value"
            :sort-loading="sorting.loading.value"
            :hidden-columns="hiddenColumns"
            @update:sort="sorting.setSort"
        >
            <template #cell-name="{ row: member }">
                <span class="font-medium">{{ member.name }}</span>
                <span v-if="member.isYou" class="ml-1 text-muted-foreground">{{
                    $t('(you)')
                }}</span>
                <Badge
                    v-if="member.isPlatformAdmin"
                    variant="outline"
                    class="ml-2"
                    :title="
                        $t(
                            'Runs this service. Platform admins never need to be in a company: deactivate them if you didn\'t invite them.',
                        )
                    "
                    >{{ $t('Platform admin') }}</Badge
                >
            </template>
            <template #cell-role="{ row: member }">
                {{ roleLabel(member) }}
            </template>
            <template #cell-status="{ row: member }">
                <MembershipStatusBadge :status="member.status" />
            </template>
            <template #cell-actions="{ row: member }">
                <DropdownMenu v-if="hasActions(member)">
                    <DropdownMenuTrigger as-child>
                        <Button
                            variant="ghost"
                            size="icon"
                            :aria-label="
                                $t('Actions for :name', { name: member.name })
                            "
                            :data-member-actions="member.id"
                        >
                            <MoreHorizontal />
                        </Button>
                    </DropdownMenuTrigger>
                    <DropdownMenuContent align="end">
                        <DropdownMenuItem
                            v-if="member.can.update"
                            @select="memberChangingRole = member"
                        >
                            {{ $t('Change role') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="member.can.resendInvitation"
                            @select="resendInvitation(member)"
                        >
                            {{ $t('Resend invitation') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="member.can.reactivate"
                            @select="reactivate(member)"
                        >
                            {{ $t('Reactivate') }}
                        </DropdownMenuItem>
                        <DropdownMenuItem
                            v-if="member.can.deactivate"
                            variant="destructive"
                            @select="memberBeingDeactivated = member"
                        >
                            {{
                                isInvitation(member)
                                    ? $t('Withdraw invitation')
                                    : $t('Deactivate')
                            }}
                        </DropdownMenuItem>
                    </DropdownMenuContent>
                </DropdownMenu>
            </template>
        </DataTable>

        <Pagination :paginator="users" :list="list" />
    </div>

    <ChangeRoleDialog
        v-if="memberChangingRole"
        :member="memberChangingRole"
        :roles="roles"
        :open="true"
        @update:open="closeChangeRole"
    />

    <ConfirmActionDialog
        v-if="memberBeingDeactivated && isInvitation(memberBeingDeactivated)"
        :action="
            DeactivateMembershipController.form({
                membership: memberBeingDeactivated.id,
            })
        "
        :title="
            $t('Withdraw the invitation to :name?', {
                name: memberBeingDeactivated.name,
            })
        "
        :description="
            $t(
                'The invitation link stops working and the invitation leaves this list. You can invite them again later.',
            )
        "
        :confirm-label="$t('Withdraw invitation')"
        :open="true"
        @update:open="closeDeactivate"
    />
    <ConfirmActionDialog
        v-else-if="memberBeingDeactivated"
        :action="
            DeactivateMembershipController.form({
                membership: memberBeingDeactivated.id,
            })
        "
        :title="$t('Deactivate :name?', { name: memberBeingDeactivated.name })"
        :description="
            $t(
                'They can\'t open this company until an admin reactivates them. Their account, their other companies and everything they did here stay.',
            )
        "
        :confirm-label="$t('Deactivate')"
        :open="true"
        @update:open="closeDeactivate"
    />
</template>
