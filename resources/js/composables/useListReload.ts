import { onScopeDispose, readonly, ref } from 'vue';
import type { DeepReadonly, Ref } from 'vue';
import { SLOW_NAVIGATION_MS } from '@/composables/useNavigationState';

/** The Inertia visit callbacks of one reload: they end its loading state, or undo its changes if it fails. */
export type ReloadCallbacks = {
    onFinish: () => void;
    /** The server refused the request: the rows are still the old ones. */
    onError: () => void;
    /** The server answered with an error page: the rows are still the old ones. */
    onHttpException: () => void;
    /** The request never reached the server: the rows are still the old ones. */
    onNetworkError: () => void;
    /** Another visit replaced the request: the rows are still the old ones. */
    onCancel: () => void;
};

export type ListReloadOptions = {
    /** Called when this request fails or is cancelled while it is still the newest one. */
    onFailed?: () => void;
};

/** Callbacks for an Inertia `Link` that loads another view of the list, such as the next page. */
export type ListLinkVisit = ReloadCallbacks & {
    /** Returns false to drop the click while the list is waiting for an answer. */
    onBefore: () => boolean;
    onStart: () => void;
};

export type UseListReloadReturn = {
    /**
     * True once the list has been waiting for new rows longer than SLOW_NAVIGATION_MS, until they arrive.
     * Fast answers never set it, so a list that filters quickly does not flicker.
     */
    loading: DeepReadonly<Ref<boolean>>;
    /** The number of the newest request; a reload that comes later always has a higher one. */
    newestRequest: DeepReadonly<Ref<number>>;
    /** Asks the server for the list again and returns the request's number. */
    reload: (options?: ListReloadOptions) => number;
    /**
     * For a link that loads the list itself (the page numbers): its visits count as reloads too, so they
     * show the placeholder rows and a newer reload replaces them. A click while another reload is pending
     * is dropped: the link's address carries the filters of the last answer, not the ones on screen.
     * Make one per link.
     */
    linkVisit: () => ListLinkVisit;
};

/**
 * The loading state of a list that the server filters, sorts and pages. Every reload of the list goes
 * through here (search, filters, sorting and paging alike), so only the newest request decides when
 * loading ends. The page passes its own reload: a partial `router.get` with its filters.
 */
export function useListReload(
    load: (callbacks: ReloadCallbacks) => void,
): UseListReloadReturn {
    const loading = ref(false);
    /** True from the moment a reload is asked for until the newest one has its answer, however fast. */
    const pending = ref(false);
    const newestRequest = ref(0);
    let slowTimer: ReturnType<typeof setTimeout> | undefined;

    function stopLoading(): void {
        clearTimeout(slowTimer);
        slowTimer = undefined;
        loading.value = false;
        pending.value = false;
    }

    /** Counts a new request as the newest and returns the callbacks for its visit. */
    function begin(options: ListReloadOptions = {}): ReloadCallbacks {
        const request = ++newestRequest.value;
        pending.value = true;
        const isNewest = (): boolean => request === newestRequest.value;
        const failed = (): void => {
            if (isNewest()) {
                options.onFailed?.();
            }
        };

        // The quarter second counts from the first change the list is waiting for, and a reload that
        // interrupts a slow one keeps its placeholder rows instead of showing the old rows again.
        if (!loading.value && slowTimer === undefined) {
            slowTimer = setTimeout(() => {
                slowTimer = undefined;
                loading.value = true;
            }, SLOW_NAVIGATION_MS);
        }

        return {
            onFinish: () => {
                if (isNewest()) {
                    stopLoading();
                }
            },
            onError: failed,
            onHttpException: failed,
            onNetworkError: failed,
            onCancel: failed,
        };
    }

    function reload(options: ListReloadOptions = {}): number {
        // Counted before the visit starts, so the request it interrupts is no longer the newest.
        load(begin(options));

        return newestRequest.value;
    }

    function linkVisit(): ListLinkVisit {
        let visit: ReloadCallbacks | null = null;

        // Counted on start, once the click has passed onBefore and the visit is really made.
        return {
            onBefore: () => !pending.value,
            onStart: () => (visit = begin()),
            onFinish: () => visit?.onFinish(),
            onError: () => visit?.onError(),
            onHttpException: () => visit?.onHttpException(),
            onNetworkError: () => visit?.onNetworkError(),
            onCancel: () => visit?.onCancel(),
        };
    }

    onScopeDispose(() => clearTimeout(slowTimer));

    return {
        loading: readonly(loading),
        newestRequest: readonly(newestRequest),
        reload,
        linkVisit,
    };
}
