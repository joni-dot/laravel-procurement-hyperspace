import type { PointerDownOutsideEvent } from 'reka-ui';

let lastPressWasOnMessage = false;

/**
 * Notes where each press begins: with a touch screen the dialog hears of it only when the finger lifts, and
 * the message may be gone by then. A dialog turns the mouse off for the messages, so a press on one lands on
 * the dark background behind it, and only its place tells that it was meant for the message. They stay that
 * way on purpose: a message never blocks a button of the dialog under it.
 */
export function initializePressOnMessage(): void {
    document.addEventListener(
        'pointerdown',
        ({ clientX, clientY }) => {
            lastPressWasOnMessage = [
                ...document.querySelectorAll('[data-sonner-toast]'),
            ].some((message) => {
                const box = message.getBoundingClientRect();

                return (
                    clientX >= box.left &&
                    clientX <= box.right &&
                    clientY >= box.top &&
                    clientY <= box.bottom
                );
            });
        },
        { capture: true },
    );
}

/** A press on a message ("Supplier created.") doesn't close an open dialog, which lost what was typed in it. */
export function keepOpenWhenOnMessage(event: PointerDownOutsideEvent): void {
    if (lastPressWasOnMessage) {
        event.preventDefault();
    }
}
