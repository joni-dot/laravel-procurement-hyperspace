import type { PointerDownOutsideEvent } from 'reka-ui';
import { isWhereMessageWas } from '@/lib/messagePlaces';

let lastPressWasOnMessage = false;

/**
 * A press on a message doesn't take the focus from the field someone is typing in, with a dialog open or on the
 * close button: the dialog would take it back with the whole text selected, and the next key would replace it.
 */
function wouldLoseFocus({ target }: MouseEvent): boolean {
    const message =
        target instanceof Element && target.closest('[data-sonner-toast]');

    return (
        !!message &&
        (target.closest('[data-close-button]') !== null ||
            document.querySelector('[role="dialog"]') !== null)
    );
}

/**
 * Notes where each press begins: with a touch screen the dialog hears of it only when the finger lifts, and
 * the message may be gone by then, or have moved. Then only its place tells that the press was meant for it.
 */
export function initializePressOnMessage(): void {
    document.addEventListener(
        'pointerdown',
        (event) => {
            // The space between two messages is part of the lower one, but outside its place.
            lastPressWasOnMessage =
                (event.target instanceof Element &&
                    event.target.closest('[data-sonner-toast]') !== null) ||
                isWhereMessageWas(event);
        },
        { capture: true },
    );

    document.addEventListener('mousedown', (event) => {
        if (wouldLoseFocus(event)) {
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
