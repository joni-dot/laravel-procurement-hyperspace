import type { DataTableColumn } from '@/types';

/** The columns a table draws: every column the person hasn't hidden, plus those that can't be hidden. */
export function visibleColumns(
    columns: DataTableColumn[],
    hiddenColumns: string[],
): DataTableColumn[] {
    return columns.filter(
        (column) =>
            column.hideable === false || !hiddenColumns.includes(column.key),
    );
}
