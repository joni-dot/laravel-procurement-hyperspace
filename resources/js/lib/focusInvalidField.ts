import { router } from '@inertiajs/vue3';

/**
 * After a save comes back with field errors, focus the first field marked invalid (InputError marks it), so a
 * keyboard or screen-reader user lands on what to fix. Only when focus was lost: the save button is disabled
 * while saving, which sends focus to the page itself. A form that keeps focus somewhere on purpose (quick
 * add's box, "Reload page" in the outdated-form message) is left alone.
 */
export function initializeFocusInvalidField(): void {
    let savedWithErrors = false;

    router.on('error', () => {
        savedWithErrors = true;
    });

    router.on('finish', () => {
        if (!savedWithErrors) {
            return;
        }

        savedWithErrors = false;
        // After the page has drawn the errors and InputError has marked the fields.
        window.setTimeout(focusFirstInvalidField);
    });
}

function focusFirstInvalidField(): void {
    const active = document.activeElement;
    if (active && active !== document.body) {
        return;
    }

    // In an open dialog, its own field; the page behind it may have older errors.
    const scope = document.querySelector('[role="dialog"]') ?? document;
    const field = scope.querySelector<HTMLElement>('[aria-invalid="true"]');
    field?.focus();

    // Focus brings only the field into view; its message is below it (InputError's id), and on a phone it was
    // left under the bottom edge.
    if (field?.id) {
        document
            .getElementById(`${field.id}-error`)
            ?.scrollIntoView({ block: 'nearest', inline: 'nearest' });
    }
}
