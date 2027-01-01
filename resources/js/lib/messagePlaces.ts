/**
 * How long the messages keep moving after one arrives or starts to go away: those below follow about half a
 * second later and slide for 0.4 seconds.
 */
const MOVING_MS = 1000;

/** Messages that were there before a phone's side menu opened lie under it (AppMessages.vue). */
const UNDER_SIDE_MENU = '.under-side-menu';

export type Point = Pick<MouseEvent, 'clientX' | 'clientY'>;

type Places = Map<Element, DOMRect>;

/** Where the messages last stood still, and while they move also every place they just left. */
let settledPlaces: Places = new Map();
let leftPlaces: DOMRect[] = [];
let settling: ReturnType<typeof setTimeout> | undefined;

/** Not one that left together with its page, such as after signing in. */
function isInSight(message: Element): boolean {
    return message.isConnected && !message.closest(UNDER_SIDE_MENU);
}

function currentPlaces(): Places {
    return new Map(
        [
            ...document.querySelectorAll(
                '[data-sonner-toast][data-visible="true"]',
            ),
        ]
            .filter(isInSight)
            .map((message) => [message, message.getBoundingClientRect()]),
    );
}

function rememberLeftPlaces(): void {
    const settled = [...settledPlaces]
        .filter(([message]) => isInSight(message))
        .map(([, place]) => place);

    leftPlaces.push(...settled, ...currentPlaces().values());
    settledPlaces.clear();
    clearTimeout(settling);
    settling = setTimeout(() => {
        leftPlaces = [];
        settledPlaces = currentPlaces();
    }, MOVING_MS);
}

/** Runs each time a message arrives or starts to go away. */
export function onMessagesChange(listener: () => void): void {
    new MutationObserver(listener).observe(document.body, {
        subtree: true,
        // Only messages have these. The rows of the package list have "data-index", which changes on every scroll.
        attributeFilter: ['data-mounted', 'data-removed'],
    });
}

export function initializeMessagePlaces(): void {
    onMessagesChange(rememberLeftPlaces);
}

function isWithin(place: DOMRect, { clientX, clientY }: Point): boolean {
    return (
        clientX >= place.left &&
        clientX <= place.right &&
        clientY >= place.top &&
        clientY <= place.bottom
    );
}

export function messageAt(point: Point): Element | undefined {
    return [...currentPlaces()].find(([, place]) =>
        isWithin(place, point),
    )?.[0];
}

/** Also where a message was a moment ago: it went away, or moved, just as someone pressed it. */
export function isWhereMessageWas(point: Point): boolean {
    return (
        messageAt(point) !== undefined ||
        leftPlaces.some((place) => isWithin(place, point))
    );
}
