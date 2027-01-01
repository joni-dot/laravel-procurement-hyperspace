/** Safari only looks for a listener on what was tapped and around it, so one that does nothing is enough. */
function hearTapsOn(element: Node): void {
    if (element instanceof HTMLElement) {
        element.addEventListener('click', () => {});
    }
}

/** Any browser on an iPhone or iPad: they look like Safari on a Mac, which knows no touch events. */
function isSafariWithTouch(): boolean {
    return navigator.vendor.startsWith('Apple') && 'ontouchstart' in window;
}

/**
 * Safari on an iPhone sends no click for a tap on something that doesn't listen for one, not even to listeners
 * on the document or the body. Open dialogs and menus wait there for that click, so a tap beside them didn't
 * close them. They and their backgrounds are put straight into the body, next to the app itself. Only there:
 * some screen readers on a computer call all text inside something with a click listener "clickable".
 */
export function initializeTapsOutside(): void {
    if (!isSafariWithTouch()) {
        return;
    }

    document.body.childNodes.forEach(hearTapsOn);

    new MutationObserver((changes) =>
        changes.forEach(({ addedNodes }) => addedNodes.forEach(hearTapsOn)),
    ).observe(document.body, { childList: true });
}
