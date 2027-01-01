import type { PointerDownOutsideEvent } from 'reka-ui';

/**
 * How long the messages keep moving after one arrives or starts to go away: those below follow about half a
 * second later and slide for 0.4 seconds.
 */
const MOVING_MS = 1000;

let lastPressWasOnMessage = false;
let settledPlaces: DOMRect[] = [];
let lastChange = -Infinity;
let settling: ReturnType<typeof setTimeout> | undefined;

function placesOfMessages(): DOMRect[] {
    return [
        ...document.querySelectorAll(
            '[data-sonner-toast][data-visible="true"]',
        ),
    ].map((message) => message.getBoundingClientRect());
}

/** A message that goes away, or moves up, just as someone presses it: the press was meant for it. */
function rememberPlacesOfMessages(): void {
    new MutationObserver(() => {
        lastChange = performance.now();
        clearTimeout(settling);
        settling = setTimeout(() => {
            settledPlaces = placesOfMessages();
        }, MOVING_MS);
    }).observe(document.body, {
        subtree: true,
        // Only messages have these. The rows of the package list have "data-index", which changes on every scroll.
        attributeFilter: ['data-mounted', 'data-removed'],
    });
}

/**
 * Notes where each press begins: with a touch screen the dialog hears of it only when the finger lifts, and
 * the message may be gone by then. A dialog turns the mouse off for the messages, so a press on one lands on
 * the dark background behind it, and only its place tells that it was meant for the message. They stay that
 * way on purpose, all but their close button: a message never blocks a button of the dialog under it.
 */
export function initializePressOnMessage(): void {
    rememberPlacesOfMessages();

    document.addEventListener(
        'pointerdown',
        ({ clientX, clientY }) => {
            const isMoving = performance.now() - lastChange < MOVING_MS;

            lastPressWasOnMessage = [
                ...placesOfMessages(),
                ...(isMoving ? settledPlaces : []),
            ].some(
                (place) =>
                    clientX >= place.left &&
                    clientX <= place.right &&
                    clientY >= place.top &&
                    clientY <= place.bottom,
            );
        },
        { capture: true },
    );

    // A message's close button doesn't take the focus from the field someone is typing in: an open dialog would
    // take it back with the whole text selected, and the next key would replace it.
    document.addEventListener('mousedown', (event) => {
        if (
            event.target instanceof Element &&
            event.target.closest('[data-sonner-toast] [data-close-button]')
        ) {
            event.preventDefault();
        }
    });
}

/** A press on a message ("Supplier created.") doesn't close an open dialog, which lost what was typed in it. */
export function keepOpenWhenOnMessage(event: PointerDownOutsideEvent): void {
    if (lastPressWasOnMessage) {
        event.preventDefault();
    }
}
