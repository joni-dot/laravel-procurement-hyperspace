/**
 * A whole number of zero or more as typed into a text field, read the way the server's checks read it
 * (spaces around it and a leading zero are fine, as in App\Http\WholeNumberText; a sign or decimals are
 * not), or null. For previews, which must not count what a save would refuse.
 */
export function typedWholeNumber(typed: string | number): number | null {
    const text = String(typed).trim();

    return /^\d+$/.test(text) ? Number(text) : null;
}
