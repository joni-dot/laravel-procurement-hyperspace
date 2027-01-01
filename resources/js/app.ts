import type { SharedPageProps } from '@inertiajs/core';
import { createInertiaApp, usePage } from '@inertiajs/vue3';
import { initializeTheme } from '@/composables/useAppearance';
import {
    initializeNavigationState,
    SLOW_NAVIGATION_MS,
} from '@/composables/useNavigationState';
import AppLayout from '@/layouts/AppLayout.vue';
import AuthLayout from '@/layouts/AuthLayout.vue';
import SettingsLayout from '@/layouts/settings/Layout.vue';
import { initializeFlashToast } from '@/lib/flashToast';
import { loadLanguage, pageLocale, trans } from '@/lib/i18n';
import { initializeMessageKeyboard } from '@/lib/messageKeyboard';
import { initializeFocusInvalidField } from '@/lib/focusInvalidField';
import { initializeNotificationsAfterBack } from '@/lib/notificationsAfterBack';
import { builtInAppName } from '@/lib/appName';
import { initializePrefetchCache } from '@/lib/prefetchCache';
import { initializeMessagePlaces } from '@/lib/messagePlaces';
import { initializePressOnMessage } from '@/lib/pressOnMessage';
import { initializeRestOnMessage } from '@/lib/restOnMessage';
import { initializeTapsOutside } from '@/lib/tapsOutside';
import { setUrlDefaults } from '@/wayfinder';

const appName = builtInAppName;

// Loaded before the first render so the page never flashes untranslated text.
await loadLanguage(pageLocale());

void createInertiaApp({
    title: (title) => (title ? `${title} - ${appName}` : appName),
    layout: (name, page) => {
        switch (true) {
            case name.startsWith('auth/'):
                return AuthLayout;
            // Error pages of guests and server faults come without shared data, so without the app's menu.
            case name.startsWith('errors/'):
                return (page.props as Partial<SharedPageProps>).auth?.user
                    ? AppLayout
                    : AuthLayout;
            // Modules add to account settings pages as sections (App\Pages\PageSections), not pages of their own.
            case name.startsWith('settings/'):
                return [AppLayout, SettingsLayout];
            default:
                return AppLayout;
        }
    },
    withApp: (app) => {
        app.config.globalProperties.$t = trans;
        // Focuses the element, or the first field inside it when it wraps one (the two-factor code box).
        // The autofocus attribute is not enough: Safari's engine ignores it on fields added after load.
        app.directive('focus', {
            mounted: (el: HTMLElement, shouldFocus) => {
                if (shouldFocus.value === false) {
                    return;
                }

                const field = el.matches('input, select, textarea, button')
                    ? el
                    : el.querySelector<HTMLElement>('input, select, textarea');
                (field ?? el).focus();
            },
        });
    },
    progress: {
        // Inertia puts the colour into the bar's style as it is, so the variable follows light and dark mode.
        color: 'var(--primary)',
        delay: SLOW_NAVIGATION_MS,
        showSpinner: false,
    },
});

// Links inside a company get its address filled in, like route() does on the server. The page's
// props don't exist yet while the app starts up.
setUrlDefaults(() => ({ company: usePage().props?.company?.slug }));

// This will set light / dark mode on page load...
initializeTheme();

// This will listen for flash toast data from the server...
initializeFlashToast();

initializeMessagePlaces();
initializePressOnMessage();
initializeRestOnMessage();

initializeMessageKeyboard();

initializeTapsOutside();

initializeNavigationState();

initializePrefetchCache();

initializeNotificationsAfterBack();

initializeFocusInvalidField();
