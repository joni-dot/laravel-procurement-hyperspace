/**
 * Clears the errors of single reminder boxes ("reminder_days.1") after a box was removed: the boxes after it
 * moved up, so each error would show under the wrong box. The list's own error ("Add at most 5 reminders")
 * stays.
 */
export function clearReminderBoxErrors(
    errors: Record<string, string>,
    clearErrors: (...fields: string[]) => void,
): void {
    const fields = Object.keys(errors).filter((field) =>
        field.startsWith('reminder_days.'),
    );

    // With no fields named, clearErrors() would clear every error of the form.
    if (fields.length > 0) {
        clearErrors(...fields);
    }
}
