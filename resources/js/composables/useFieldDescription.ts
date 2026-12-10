import { watchPostEffect } from 'vue';

type FieldDescription = {
    // The id of the field described, as its label's `for` names it.
    field: () => string | undefined;
    // The id of the element that describes it: a hint, or an error message.
    description: () => string | undefined;
    // Whether the description is shown now.
    shown: () => boolean;
    // An error also marks the field invalid.
    invalid?: boolean;
};

/**
 * Ties a text shown under a field to the field (aria-describedby, and aria-invalid for an error), so a screen
 * reader reads it with the field (WCAG 1.3.1, 3.3.1). The field is often inside a component of its own,
 * so it is found by its id once it is in the page.
 */
export function useFieldDescription(options: FieldDescription): void {
    // After rendering, also the first time: a text present when the field first appears (a form shown again
    // with its errors) must be tied to the field too, and the field exists only once it is in the page.
    watchPostEffect((onCleanup) => {
        const fieldId = options.field();
        const id = options.description();
        const element = fieldId ? document.getElementById(fieldId) : null;
        if (!options.shown() || !element || !id) {
            return;
        }

        // An error is read first: it is what the person came back to the field for.
        setDescribedBy(
            element,
            options.invalid
                ? [id, ...describedBy(element)]
                : [...describedBy(element), id],
        );
        if (options.invalid) {
            element.setAttribute('aria-invalid', 'true');
        }

        onCleanup(() => {
            setDescribedBy(
                element,
                describedBy(element).filter((other) => other !== id),
            );
            if (options.invalid) {
                element.removeAttribute('aria-invalid');
            }
        });
    });
}

function describedBy(element: HTMLElement): string[] {
    return (element.getAttribute('aria-describedby') ?? '')
        .split(' ')
        .filter(Boolean);
}

function setDescribedBy(element: HTMLElement, ids: string[]): void {
    const unique = [...new Set(ids)];
    if (unique.length) {
        element.setAttribute('aria-describedby', unique.join(' '));
    } else {
        element.removeAttribute('aria-describedby');
    }
}
