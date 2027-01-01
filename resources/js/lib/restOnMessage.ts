import { messageAt } from '@/lib/messagePlaces';

const MESSAGES = '[data-sonner-toaster]';

let isResting = false;
let isTouching = false;
let isTelling = false;

/** The library pauses and restarts the messages when it hears these. */
function tellMessages(event: Event): void {
    isTelling = true;
    document.querySelector(MESSAGES)?.dispatchEvent(event);
    isTelling = false;
}

function rest(): void {
    isResting = true;
    tellMessages(new MouseEvent('mouseenter'));
}

function stopResting(): void {
    if (isResting) {
        isResting = false;
        tellMessages(new MouseEvent('mouseleave'));
    }
}

/**
 * A message without a close button may cover a button of the dialog under it. Someone who pressed there leaves
 * the mouse where it is, waiting for the message to go.
 */
function mayStay(message: Element): boolean {
    return (
        message.querySelector('[data-close-button]') !== null ||
        document.querySelector('[role="dialog"]') === null
    );
}

function followMouse(event: MouseEvent): void {
    if (isTelling) {
        return;
    }

    if (event.target instanceof Element && event.target.closest(MESSAGES)) {
        // Only this file decides when messages stay, or the library would do it for a tap as well.
        event.stopPropagation();
    }

    // After a tap the browser also sends mouse events, which would keep the message until the next tap elsewhere.
    const message = isTouching ? undefined : messageAt(event);

    if (message && mayStay(message)) {
        rest();
    } else {
        stopResting();
    }
}

/** A press that begins on a message and ends elsewhere, because it went away: the library kept waiting for it. */
function endPress({ target }: PointerEvent): void {
    if (!(target instanceof Element && target.closest(MESSAGES))) {
        tellMessages(new PointerEvent('pointerup'));
    }
}

/**
 * Messages stay while the mouse rests on one, so that it can be read to the end: also on those below the newest,
 * which don't take the mouse (Sonner.vue).
 */
export function initializeRestOnMessage(): void {
    const early = { capture: true, passive: true };

    for (const type of ['pointerdown', 'pointermove'] as const) {
        document.addEventListener(
            type,
            ({ pointerType }) => {
                isTouching = pointerType === 'touch';
            },
            early,
        );
    }

    // A message that arrives under a resting mouse sends only "mouseover".
    for (const type of ['mousemove', 'mouseover'] as const) {
        document.addEventListener(type, followMouse, early);
    }

    for (const type of ['mouseenter', 'mouseleave'] as const) {
        document.addEventListener(
            type,
            (event) => {
                if (
                    !isTelling &&
                    event.target instanceof Element &&
                    event.target.matches(MESSAGES)
                ) {
                    event.stopPropagation();
                }
            },
            early,
        );
    }

    document.addEventListener('pointerup', endPress, early);
    document.addEventListener('pointercancel', endPress, early);
    document.documentElement.addEventListener('mouseleave', stopResting);
}
