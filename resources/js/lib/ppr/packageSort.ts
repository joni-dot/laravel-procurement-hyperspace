import { compareValues } from '@/composables/useClientSort';
import type { SortValue } from '@/composables/useClientSort';
import {
    DEFAULT_PACKAGE_SORT,
    isPackageColumnKey,
    packageColumns,
} from '@/lib/ppr/packageColumns';
import type { PackageColumnKey } from '@/lib/ppr/packageColumns';
import type { SortDirection, TableSort } from '@/types';
import type { PackageRow, PackageStatus, PurchaseType } from '@/types/ppr';

/**
 * The order of the package list. The list is loaded whole, so ordering happens in the page: the
 * sub-packages of each package are ordered among themselves (see sortedPackageTree), and the chosen
 * column travels in the page address like the filters, so a reload or a shared link keeps it.
 */

/** What a sort needs to know besides the rows: the lifecycle order of the statuses and the type labels. */
export type PackageSortContext = {
    statusOrder: ReadonlyMap<PackageStatus, number>;
    purchaseTypeLabels: ReadonlyMap<PurchaseType, string>;
};

export type PackageComparator = (a: PackageRow, b: PackageRow) => number;

// None, then amber, then red: the level is a value of its own, not a missing one.
const RISK_LEVEL_ORDER = { amber: 1, red: 2 } as const;

const DIRECTIONS: readonly SortDirection[] = ['asc', 'desc'];

function sortableColumnKeys(): readonly string[] {
    return packageColumns()
        .filter((column) => column.sortable)
        .map((column) => column.key);
}

/**
 * The sort a page address asks for, or null for the default order. A column the list can't sort by,
 * or a direction it doesn't know, means the default, so an old link still opens the list.
 */
export function packageSortFromQuery(query: URLSearchParams): TableSort | null {
    const column = query.get('sort') ?? '';
    const direction = query.get('direction') ?? '';

    if (
        !sortableColumnKeys().includes(column) ||
        !(DIRECTIONS as readonly string[]).includes(direction)
    ) {
        return null;
    }

    return withoutDefault({ column, direction: direction as SortDirection });
}

/** The address parameters for a sort, none for the default order. */
export function packageSortToQuery(
    sort: TableSort | null,
): Record<string, string> {
    return sort === null
        ? {}
        : { sort: sort.column, direction: sort.direction };
}

/** The default order (the tree order, by number) is kept as null, so the address stays clean. */
export function withoutDefault(sort: TableSort): TableSort | null {
    return sort.column === DEFAULT_PACKAGE_SORT.column &&
        sort.direction === DEFAULT_PACKAGE_SORT.direction
        ? null
        : sort;
}

/**
 * How to order two packages that share a parent, or null for the tree order. Empty values go last in
 * both directions; packages that compare equal keep the tree order.
 */
export function packageComparator(
    sort: TableSort | null,
    rows: PackageRow[],
    context: PackageSortContext,
): PackageComparator | null {
    if (sort === null || !isPackageColumnKey(sort.column)) {
        return null;
    }

    const value = sortValueReader(sort.column, rows, context);

    if (value === null) {
        return null;
    }

    return (a, b) => compareValues(value(a), value(b), sort.direction);
}

function sortValueReader(
    column: PackageColumnKey,
    rows: PackageRow[],
    context: PackageSortContext,
): ((row: PackageRow) => SortValue) | null {
    switch (column) {
        case 'number':
            return treeOrderReader(rows);
        case 'title':
            return (row) => row.title;
        case 'status':
            return (row) => context.statusOrder.get(row.status) ?? null;
        case 'risk':
            return (row) =>
                row.risk === null ? 0 : RISK_LEVEL_ORDER[row.risk.level];
        case 'next_milestone':
            return (row) => row.nextMilestoneDate;
        case 'need_date':
            return (row) => row.needDate;
        case 'expected':
            return (row) => row.expectedNeedDate;
        case 'float':
            return (row) => row.floatDays;
        case 'type':
            return (row) =>
                row.purchaseType === null
                    ? null
                    : (context.purchaseTypeLabels.get(row.purchaseType) ??
                      null);
        case 'owner':
            return (row) => row.ownerName;
        case 'buyer':
            return (row) => row.buyerName;
        case 'actions':
            return null;
    }
}

/**
 * The server already sends the rows in number order, which knows that ".100" comes after ".99", so
 * the number column orders by the place each row has in that order.
 */
function treeOrderReader(rows: PackageRow[]): (row: PackageRow) => SortValue {
    const places = new Map(rows.map((row, index) => [row.id, index]));

    return (row) => places.get(row.id) ?? null;
}
