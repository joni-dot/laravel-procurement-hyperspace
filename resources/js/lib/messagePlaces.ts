/**
 * How long the messages keep moving after one arrives or starts to go away: those below follow about half a
 * second later and slide for 0.4 seconds.
 */
const MOVING_MS = 1000;

/** Not those that lie under a phone's side menu (AppMessages.vue). */
const VISIBLE_MESSAGES =
    '[data-sonner-toaster]:not(.under-side-menu) [data-sonner-toast][data-visible="true"]';

type Places = Map<Element, DOMRect>;

/** Where the messages last stood still, and while they move also every place they just left. */
let settledPlaces: Places = new Map();
let leftPlaces: DOMRect[] = [];
let settling: ReturnType<typeof setTimeout> | undefined;

function currentPlaces(): Places {
    return new Map(
        [...document.querySelectorAll(VISIBLE_MESSAGES)].map((message) => [
            message,
            message.getBoundingClientRect(),
        ]),
    );
}

function rememberLeftPlaces(): void {
    // Messages that left together with their page, such as after signing in, are no longer connected.
    const settled = [...settledPlaces]
        .filter(([message]) => message.isConnected)
        .map(([, place]) => place);

    leftPlaces.push(...settled, ...currentPlaces().values());
    settledPlaces.clear();
    clearTimeout(settling);
    settling = setTimeout(() => {
        leftPlaces = [];
        settledPlaces = currentPlaces();
    }, MOVING_MS);
}

export function initializeMessagePlaces(): void {
    new MutationObserver(rememberLeftPlaces).observe(document.body, {
        subtree: true,
        // Only messages have these. The rows of the package list have "data-index", which changes on every scroll.
        attributeFilter: ['data-mounted', 'data-removed'],
    });
}

function isWithin(place: DOMRect, { clientX, clientY }: MouseEvent): boolean {
    return (
        clientX >= place.left &&
        clientX <= place.right &&
        clientY >= place.top &&
        clientY <= place.bottom
    );
}

function hasMessages(): boolean {
    return settledPlaces.size > 0 || leftPlaces.length > 0;
}

export function messageAt(event: MouseEvent): Element | undefined {
    if (!hasMessages()) {
        return undefined;
    }

    return [...currentPlaces()].find(([, place]) =>
        isWithin(place, event),
    )?.[0];
}

/** Also where a message was a moment ago: it went away, or moved, just as someone pressed it. */
export function isWhereMessageWas(event: MouseEvent): boolean {
    return (
        messageAt(event) !== undefined ||
        leftPlaces.some((place) => isWithin(place, event))
    );
}
