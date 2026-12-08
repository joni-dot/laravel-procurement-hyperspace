/**
 * A whole number of zero or more as typed into a text field, read the way the server's checks read it
 * (spaces around it are fine, a sign, decimals or a leading zero are not), or null. For previews, which must
 * not count what a save would refuse.
 */
export function typedWholeNumber(typed: string | number): number | null {
    const text = String(typed).trim();

    return /^(0|[1-9]\d*)$/.test(text) ? Number(text) : null;
}
