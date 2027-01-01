import { messageAt, onMessagesChange } from '@/lib/messagePlaces';
import type { Point } from '@/lib/messagePlaces';

const CHECK_MS = 200;

/** Where the mouse is. Unknown while someone uses a finger, or has the mouse outside the window. */
let mouse: Point | undefined;
let isPressing = false;
let pressBeganOnMessage = false;
let checking: ReturnType<typeof setInterval> | undefined;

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

/** The library pauses the messages on "mouseenter" and lets them go on with "mouseleave". */
function tellWhetherToStay(): void {
    const messages = document.querySelector('[data-sonner-toaster]');

    if (!messages?.querySelector('[data-sonner-toast]')) {
        clearInterval(checking);
        checking = undefined;

        return;
    }

    if (pressBeganOnMessage && !isPressing) {
        // The library also keeps them during a press, and misses the end of one that ends elsewhere or is
        // cancelled. Once is enough: an open list (Select) takes it for the end of its own press.
        pressBeganOnMessage = false;
        messages.dispatchEvent(new PointerEvent('pointerup'));
    }

    const message = mouse && messageAt(mouse);
    messages.dispatchEvent(
        new MouseEvent(
            message && mayStay(message) ? 'mouseenter' : 'mouseleave',
        ),
    );
}

/**
 * Messages stay while the mouse rests on one, so that it can be read to the end: also on those below the newest,
 * which don't take the mouse (Sonner.vue). The library alone keeps them after a tap too, and for good when it
 * misses an event, for example because the message under the mouse went away. So while there are messages this
 * looks where the mouse is, a few times a second, instead of counting on each event.
 */
export function initializeRestOnMessage(): void {
    const early = { capture: true, passive: true };

    for (const type of ['pointerdown', 'pointermove'] as const) {
        document.addEventListener(
            type,
            ({ pointerType, clientX, clientY }) => {
                mouse =
                    pointerType === 'touch' ? undefined : { clientX, clientY };
            },
            early,
        );
    }

    document.addEventListener(
        'pointerdown',
        ({ target }) => {
            isPressing = true;
            pressBeganOnMessage ||=
                target instanceof Element &&
                target.closest('[data-sonner-toaster]') !== null;
        },
        early,
    );

    for (const type of ['pointerup', 'pointercancel'] as const) {
        document.addEventListener(type, () => (isPressing = false), early);
    }

    document.documentElement.addEventListener(
        'mouseleave',
        () => (mouse = undefined),
    );

    onMessagesChange(() => {
        checking ??= setInterval(tellWhetherToStay, CHECK_MS);
    });
}
