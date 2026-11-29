import { trans } from '@/lib/i18n';
import type { DataTableColumn } from '@/types';

/**
 * The columns of the package list, defined once for the headings, the rows, the loading placeholder and
 * the "Columns" menu. The number column keeps the fold button and the title the link, so neither can be
 * hidden; nor can the actions column.
 */
export type PackageColumnKey =
    | 'number'
    | 'title'
    | 'status'
    | 'risk'
    | 'next_milestone'
    | 'need_date'
    | 'expected'
    | 'float'
    | 'type'
    | 'owner'
    | 'buyer'
    | 'actions';

const PACKAGE_COLUMN_KEYS: readonly PackageColumnKey[] = [
    'number',
    'title',
    'status',
    'risk',
    'next_milestone',
    'need_date',
    'expected',
    'float',
    'type',
    'owner',
    'buyer',
    'actions',
];

export const PACKAGE_TABLE_KEY = 'ppr.packages';

/** The order the list has when no column is chosen: the tree order, by number. */
export const DEFAULT_PACKAGE_SORT = {
    column: 'number',
    direction: 'asc',
} as const;

/**
 * Fixed widths in rem, so the columns stay put while rows come and go during scrolling. The number
 * column is measured from the numbers themselves, and the title takes what is left.
 */
export const PACKAGE_COLUMN_WIDTHS_REM: Readonly<
    Partial<Record<PackageColumnKey, number>>
> = {
    status: 7,
    risk: 6,
    next_milestone: 10,
    need_date: 7,
    expected: 7,
    float: 5,
    type: 7,
    owner: 8,
    buyer: 8,
    actions: 6.5,
};

/** The title gets the rest of the table, but at least this. */
const TITLE_MIN_WIDTH_REM = 10;

export function packageColumns(): DataTableColumn[] {
    return [
        {
            key: 'number',
            label: trans('Number'),
            sortable: true,
            hideable: false,
        },
        {
            key: 'title',
            label: trans('Title'),
            sortable: true,
            hideable: false,
        },
        { key: 'status', label: trans('Status'), sortable: true },
        { key: 'risk', label: trans('Risk'), sortable: true },
        {
            key: 'next_milestone',
            label: trans('Next milestone'),
            sortable: true,
        },
        { key: 'need_date', label: trans('Need date'), sortable: true },
        { key: 'expected', label: trans('Expected'), sortable: true },
        { key: 'float', label: trans('Float'), sortable: true, align: 'right' },
        { key: 'type', label: trans('Type'), sortable: true },
        { key: 'owner', label: trans('Owner'), sortable: true },
        { key: 'buyer', label: trans('Buyer'), sortable: true },
        { key: 'actions', label: trans('Actions'), hideable: false },
    ];
}

export function isPackageColumnKey(key: string): key is PackageColumnKey {
    return (PACKAGE_COLUMN_KEYS as readonly string[]).includes(key);
}

/** The width the shown columns need besides the number column, in rem. */
export function widthRemBesidesNumber(shownColumns: DataTableColumn[]): number {
    let total = 0;

    for (const column of shownColumns) {
        total +=
            column.key === 'title'
                ? TITLE_MIN_WIDTH_REM
                : (widthRemOf(column.key) ?? 0);
    }

    return total;
}

/** The fixed width of a column, or undefined for the two that are measured: number and title. */
export function widthRemOf(key: string): number | undefined {
    return isPackageColumnKey(key) ? PACKAGE_COLUMN_WIDTHS_REM[key] : undefined;
}
