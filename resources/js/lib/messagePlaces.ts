/**
 * How long the messages keep moving after one arrives or starts to go away: those below follow about half a
 * second later and slide for 0.4 seconds.
 */
const MOVING_MS = 1000;

/** Where the messages are, and while they move also where they were. Empty once the last one is gone. */
let recentPlaces: DOMRect[] = [];
let settling: ReturnType<typeof setTimeout> | undefined;

function currentPlaces(): DOMRect[] {
    return [
        ...document.querySelectorAll(
            '[data-sonner-toast][data-visible="true"]',
        ),
    ].map((message) => message.getBoundingClientRect());
}

export function initializeMessagePlaces(): void {
    new MutationObserver(() => {
        recentPlaces.push(...currentPlaces());
        clearTimeout(settling);
        settling = setTimeout(() => {
            recentPlaces = currentPlaces();
        }, MOVING_MS);
    }).observe(document.body, {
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

export function isOnMessage(event: MouseEvent): boolean {
    return (
        recentPlaces.length > 0 &&
        currentPlaces().some((place) => isWithin(place, event))
    );
}

/** Also where a message was a moment ago: it went away, or moved, just as someone pressed it. */
export function isWhereMessageWas(event: MouseEvent): boolean {
    return (
        isOnMessage(event) ||
        recentPlaces.some((place) => isWithin(place, event))
    );
}
