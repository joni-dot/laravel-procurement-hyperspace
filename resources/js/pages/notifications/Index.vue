<script setup lang="ts">
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import { CheckCheck } from '@lucide/vue';
import { computed, useTemplateRef } from 'vue';
import MarkAllNotificationsReadController from '@/actions/App/Http/Controllers/Notifications/MarkAllNotificationsReadController';
import NotificationController from '@/actions/App/Http/Controllers/Notifications/NotificationController';
import Heading from '@/components/Heading.vue';
import Pagination from '@/components/Pagination.vue';
import { Button } from '@/components/ui/button';
import { formatDateTime } from '@/lib/format';
import { trans } from '@/lib/i18n';
import { notificationText } from '@/lib/notificationMessage';
import type { InAppNotification, Paginated } from '@/types';

defineOptions({
    layout: () => ({
        breadcrumbs: [
            {
                title: trans('Notifications'),
                href: NotificationController.index(),
            },
        ],
    }),
});

defineProps<{
    notifications: Paginated<InAppNotification>;
}>();

const page = usePage();

const hasUnread = computed(() => page.props.unreadNotificationCount > 0);
const list = useTemplateRef<HTMLUListElement>('list');

// A "Mark as read" button is gone once it has done its work, so focus moves to its notification's link,
// which stays in the same place; otherwise focus would fall to the page.
function markAsRead(notification: InAppNotification): void {
    router.patch(
        NotificationController.update.url({ notification: notification.id }),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () =>
                document
                    .getElementById(`notification-${notification.id}`)
                    ?.focus(),
        },
    );
}

// "Mark all as read" is gone once it has done its work, so focus moves to the list it changed, where a
// screen reader hears what is there now and keyboard users carry on from the top of it.
function markAllAsRead(): void {
    router.post(
        MarkAllNotificationsReadController.url(),
        {},
        {
            preserveScroll: true,
            preserveState: true,
            onSuccess: () => list.value?.focus(),
        },
    );
}
</script>

<template>
    <Head :title="$t('Notifications')" />

    <div class="flex max-w-3xl flex-1 flex-col gap-6 p-4">
        <div class="flex flex-wrap items-start justify-between gap-4">
            <Heading
                :title="$t('Notifications')"
                :description="
                    $t(
                        'About your packages, suppliers and contracts in this company, newest first',
                    )
                "
                class="mb-0"
            />
            <Button v-if="hasUnread" variant="outline" @click="markAllAsRead">
                <CheckCheck />
                {{ $t('Mark all as read') }}
            </Button>
        </div>

        <p
            v-if="notifications.data.length === 0"
            class="rounded-xl border p-6 text-sm text-muted-foreground"
        >
            {{ $t('You have no notifications.') }}
        </p>

        <ul
            v-else
            ref="list"
            tabindex="-1"
            :aria-label="$t('Notifications')"
            class="divide-y rounded-xl border"
        >
            <li
                v-for="notification in notifications.data"
                :key="notification.id"
                :class="[
                    'flex items-start gap-3 px-4 py-3',
                    { 'bg-muted/60': !notification.isRead },
                ]"
                :data-test="
                    notification.isRead
                        ? 'read-notification'
                        : 'unread-notification'
                "
            >
                <span
                    :class="[
                        'mt-1.5 size-2 shrink-0 rounded-full',
                        notification.isRead ? 'bg-transparent' : 'bg-primary',
                    ]"
                    aria-hidden="true"
                />
                <div class="min-w-0 flex-1">
                    <!-- Never prefetched: opening a notification marks it as read. -->
                    <Link
                        :id="`notification-${notification.id}`"
                        :href="
                            NotificationController.show({
                                notification: notification.id,
                            })
                        "
                        :class="[
                            'block text-sm hover:underline',
                            { 'font-medium': !notification.isRead },
                        ]"
                    >
                        {{ notificationText(notification.message)
                        }}<span v-if="!notification.isRead" class="sr-only"
                            >, {{ $t('unread') }}</span
                        >
                    </Link>
                    <p class="mt-0.5 text-xs text-muted-foreground">
                        {{ notification.source }} ·
                        <time :datetime="notification.createdAt">{{
                            formatDateTime(notification.createdAt)
                        }}</time>
                    </p>
                </div>
                <Button
                    v-if="!notification.isRead"
                    variant="ghost"
                    size="sm"
                    :aria-label="
                        $t('Mark as read: :message', {
                            message: notificationText(notification.message),
                        })
                    "
                    @click="markAsRead(notification)"
                >
                    {{ $t('Mark as read') }}
                </Button>
            </li>
        </ul>

        <Pagination :paginator="notifications" />
    </div>
</template>
