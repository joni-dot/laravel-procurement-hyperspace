import { trans } from '@/lib/i18n';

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
    // The indent of the deepest level, the fold button, the number itself and the cell's padding; never
    // narrower than the column's heading (in whatever language) with its sort arrow and the button's padding,
    // which an empty list or short numbers overlapped.
    const heading = `calc(${trans('Number').length}ch + 4rem)`;
    const numberColumn = `max(calc(${deepestLevel * 1.25}rem + ${longestNumber}ch + 4rem), ${heading})`;

    return {
        numberColumn,
        table: `calc(${numberColumn} + ${widthRemBesidesNumber}rem)`,
    };
}
