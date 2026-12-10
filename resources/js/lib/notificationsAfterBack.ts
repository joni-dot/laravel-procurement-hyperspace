import { router, usePage } from '@inertiajs/vue3';

/**
 * Back and Forward show a page with the props the browser kept from when it was first opened. Opening a
 * notification marks it as read, so without this the notifications list would show it unread again, and
 * every earlier page would show the bell's old count.
 *
 * The bell is corrected from the newest count the server sent in this tab, without a request: a partial
 * reload would run the page's whole controller again. The notifications list asks the server again for its
 * own data and the count, which is what that page is about.
 */

const NOTIFICATIONS_PAGE = 'notifications/Index';

/** The newest count the server sent, per person and company: the bell counts in one company. */
const newestCounts = new Map<string, number>();

function countKey(): string | null {
    const props = usePage().props;
    const userId = props.auth?.user?.id;
    const companySlug = props.company?.slug;

    return userId === undefined || companySlug === undefined
        ? null
        : `${userId}:${companySlug}`;
}

function rememberCount(): void {
    const key = countKey();

    if (key === null) {
        return;
    }

    const count = usePage().props.unreadNotificationCount;

    // Pages loaded on hover still hold the old count.
    if (newestCounts.has(key) && newestCounts.get(key) !== count) {
        router.flushAll();
    }

    newestCounts.set(key, count);
}

function refreshRestoredPage(): void {
    if (usePage().component === NOTIFICATIONS_PAGE) {
        router.reload({ only: ['notifications', 'unreadNotificationCount'] });

        return;
    }

    const key = countKey();

    if (key === null) {
        return;
    }

    const newest = newestCounts.get(key);

    if (newest === undefined) {
        // Back into this tab from another site, for example: nothing newer is known here.
        router.reload({ only: ['unreadNotificationCount'] });
    } else if (newest !== usePage().props.unreadNotificationCount) {
        router.replaceProp('unreadNotificationCount', newest);
    }
}

/** Called once from app.ts. */
export function initializeNotificationsAfterBack(): void {
    // Every answer from the server, also partial reloads and saves that stay on the same page.
    router.on('success', rememberCount);
    router.on('navigate', (event) => {
        if (event.detail.type === 'history') {
            refreshRestoredPage();
        } else if (event.detail.type === 'initial') {
            rememberCount();
        }
    });
}
