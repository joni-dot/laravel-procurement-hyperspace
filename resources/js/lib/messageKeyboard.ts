const MESSAGES = '[data-sonner-toaster]';

/**
 * Alt+T goes to the newest message: to its close button when it has one. The library's own shortcut lost the
 * focus again at once when something on the page had it, and kept the messages from ever going away. With a
 * dialog open the focus stays in the dialog, and the message goes away by itself.
 */
function goToNewestMessage(event: KeyboardEvent): void {
    if (!event.altKey || event.code !== 'KeyT') {
        return;
    }

    event.stopImmediatePropagation();

    if (document.querySelector('[role="dialog"]')) {
        return;
    }

    const message = document.querySelector<HTMLElement>(
        '[data-sonner-toast][data-front="true"]',
    );
    (
        message?.querySelector<HTMLElement>('[data-close-button]') ?? message
    )?.focus();
}

/**
 * Someone who reached a message with the keyboard goes back to where they were when it goes away, closed or by
 * itself. Without this the focus is lost with the message, and they start again at the top of the page. Not
 * after a press with the mouse or a finger: the page would jump back to a field they had left.
 */
export function initializeMessageKeyboard(): void {
    let cameFrom: HTMLElement | null = null;
    let usesKeyboard = false;

    window.addEventListener('keydown', () => (usesKeyboard = true), {
        capture: true,
    });
    window.addEventListener('keydown', goToNewestMessage, { capture: true });
    window.addEventListener('pointerdown', () => (usesKeyboard = false), {
        capture: true,
    });

    document.addEventListener('focusin', ({ target, relatedTarget }) => {
        const messages =
            target instanceof HTMLElement ? target.closest(MESSAGES) : null;

        if (!messages || !usesKeyboard) {
            return;
        }

        if (
            relatedTarget instanceof HTMLElement &&
            !relatedTarget.closest(MESSAGES)
        ) {
            cameFrom = relatedTarget;
        }

        const focused = target as HTMLElement;
        const observer = new MutationObserver(() => {
            if (focused.isConnected) {
                return;
            }

            observer.disconnect();

            if (document.activeElement === document.body) {
                cameFrom?.focus({ preventScroll: true });
            }
        });
        observer.observe(messages.parentElement ?? messages, {
            childList: true,
            subtree: true,
        });
        // "Blur" also comes when the message itself is removed (in some browsers) and when the person switches to
        // another window, so only a later look tells whether they moved on.
        focused.addEventListener('blur', () =>
            queueMicrotask(() => {
                if (!focused.isConnected || !document.hasFocus()) {
                    return;
                }

                observer.disconnect();

                if (!document.activeElement?.closest(MESSAGES)) {
                    cameFrom = null;
                }
            }),
        );
    });
}
