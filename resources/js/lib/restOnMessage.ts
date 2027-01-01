import { isOnMessage } from '@/lib/messagePlaces';

let isResting = false;
let isTouching = false;

function tellMessages(event: 'mouseenter' | 'mouseleave'): void {
    document
        .querySelector('[data-sonner-toaster]')
        ?.dispatchEvent(new MouseEvent(event));
}

function stopResting(): void {
    if (isResting) {
        isResting = false;
        tellMessages('mouseleave');
    }
}

/**
 * Messages stay while the mouse rests on one, so that it can be read to the end. The library does this only for
 * a message that takes the mouse, and those below the newest don't (Sonner.vue).
 */
export function initializeRestOnMessage(): void {
    // After a tap the browser also sends mouse events, which would keep the message until the next tap elsewhere.
    for (const type of ['pointerdown', 'pointermove'] as const) {
        document.addEventListener(
            type,
            ({ pointerType }) => {
                isTouching = pointerType === 'touch';
            },
            { capture: true, passive: true },
        );
    }

    // Not "pointermove": a browser may send it before telling the library that the mouse left the newest message.
    document.addEventListener(
        'mousemove',
        (event) => {
            if (isTouching) {
                isResting = false;
                tellMessages('mouseleave');
            } else if (isOnMessage(event)) {
                isResting = true;
                tellMessages('mouseenter');
            } else {
                stopResting();
            }
        },
        { passive: true },
    );
    document.documentElement.addEventListener('mouseleave', stopResting);
}
