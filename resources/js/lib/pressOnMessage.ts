import type { PointerDownOutsideEvent } from 'reka-ui';
import { isOnMessage, isWhereMessageWas } from '@/lib/messagePlaces';

const USABLE =
    'a, button, input, select, textarea, label, summary, [contenteditable], [role="option"], [role="combobox"]';

let lastPressWasOnMessage = false;

/**
 * A press on a message doesn't take the focus from the field someone is typing in. Its close button would: an
 * open dialog takes the focus back with the whole text selected, and the next key would replace it. So would
 * the dialog under a message, unless the press lands on something there that is meant to be used.
 */
function wouldLoseFocus(event: MouseEvent): boolean {
    if (!(event.target instanceof Element)) {
        return false;
    }

    if (event.target.closest('[data-sonner-toast]')) {
        return event.target.closest('[data-close-button]') !== null;
    }

    return (
        event.target.closest('[role="dialog"]') !== null &&
        event.target.closest(USABLE) === null &&
        isOnMessage(event)
    );
}

/**
 * Notes where each press begins: with a touch screen the dialog hears of it only when the finger lifts, and
 * the message may be gone by then. A dialog turns the mouse off for the messages, so a press on one lands on
 * the dark background behind it, and only its place tells that it was meant for the message. They stay that
 * way on purpose, all but their close button: a message never blocks a button of the dialog under it.
 */
export function initializePressOnMessage(): void {
    document.addEventListener(
        'pointerdown',
        (event) => {
            lastPressWasOnMessage = isWhereMessageWas(event);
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
