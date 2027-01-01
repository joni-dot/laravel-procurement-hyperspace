import { isOnMessage } from '@/lib/messagePlaces';

let isResting = false;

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
    // Not "pointermove": a browser may send it before telling the library that the mouse left the newest message.
    document.addEventListener(
        'mousemove',
        (event) => {
            if (isOnMessage(event)) {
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
