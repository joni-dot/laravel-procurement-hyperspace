import { ref } from 'vue';
import type { Ref } from 'vue';

/** How one save ended: saved, refused by the server's checks (with its reason), or not answered at all. */
export type AddResult =
    | { status: 'saved' }
    | { status: 'refused'; reason: string }
    | { status: 'failed' };

export type Refusal = {
    label: string;
    reason: string;
    /** Put back into the box to be corrected; otherwise only listed. */
    takenBack: boolean;
};

/**
 * For one-line forms where a name is typed and Enter adds it (quick add, milestones). The caller empties the box
 * at once, so the next name can be typed while one saves instead of being glued onto it or wiped by the save.
 * Items are saved one at a time, in the order typed, each with what the form held when Enter was pressed.
 *
 * - A refused item leaves the queue with its reason, so it can't hold up the ones after it; it goes back into
 *   the box when `takeBack` accepts it (the box is empty), so it can be corrected.
 * - A save that got no answer (network, server error) stops the queue; what waits is kept and sent again on
 *   the next Enter.
 */
export function useAddQueue<T>(options: {
    save: (item: T, done: (result: AddResult) => void) => void;
    label: (item: T) => string;
    takeBack: (item: T) => boolean;
}) {
    const waiting = ref([]) as Ref<T[]>;
    const sending = ref(false);
    const stopped = ref(false);
    const refusals = ref<Refusal[]>([]);
    let afterAllSaved: (() => void) | null = null;

    /** Adds an item to the end of the queue; without one, only sends again what waits. */
    function add(item: T | null): void {
        if (item !== null) {
            waiting.value.push(item);
        }

        refusals.value = [];
        stopped.value = false;
        sendNext();
    }

    function sendNext(): void {
        if (sending.value || stopped.value) {
            return;
        }

        if (waiting.value.length === 0) {
            const then = afterAllSaved;
            afterAllSaved = null;
            then?.();

            return;
        }

        const item = waiting.value[0];
        sending.value = true;
        options.save(item, (result) => {
            sending.value = false;

            if (result.status === 'failed') {
                stopped.value = true;
                afterAllSaved = null;

                return;
            }

            waiting.value.shift();

            if (result.status === 'refused') {
                refusals.value.push({
                    label: options.label(item),
                    reason: result.reason,
                    takenBack: options.takeBack(item),
                });
            }

            sendNext();
        });
    }

    /** Runs `then` at once if nothing is left to save, else after the last item waiting is saved. */
    function whenSaved(then: () => void): void {
        if (waiting.value.length === 0 || stopped.value) {
            then();
        } else {
            afterAllSaved = then;
        }
    }

    return { waiting, sending, stopped, refusals, add, whenSaved };
}

/** The result of an Inertia visit, for `done`: call its handlers from the visit's own. */
export function addResultOfVisit() {
    let result: AddResult = { status: 'failed' };

    return {
        onSuccess: () => {
            result = { status: 'saved' };
        },
        onError: (errors: Record<string, string>) => {
            result = {
                status: 'refused',
                reason: Object.values(errors)[0] ?? '',
            };
        },
        result: () => result,
    };
}
