/**
 * Column widths of the package table, shared by the table and its loading placeholder so both line up.
 * The number column fits the deepest indent and the longest number; the other shown columns add their
 * fixed widths (see packageColumns.ts).
 */
export function packageTableWidths(
    deepestLevel: number,
    longestNumber: number,
    widthRemBesidesNumber: number,
): { numberColumn: string; table: string } {
    // The indent of the deepest level, the fold button, the number itself and the cell's padding.
    const numberColumn = `calc(${deepestLevel * 1.25}rem + ${longestNumber}ch + 4rem)`;

    return {
        numberColumn,
        table: `calc(${numberColumn} + ${widthRemBesidesNumber}rem)`,
    };
}
