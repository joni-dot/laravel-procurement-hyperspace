import type { PackageRow } from '@/types/ppr';

/**
 * The rows to show from a package tree, in tree order.
 *
 * Without a filter, rows under a folded package are left out. With a filter, every
 * matching row is shown together with the packages above it, so it can be found in
 * the tree, and folding is ignored.
 */
export function visiblePackageRows(
    rows: PackageRow[],
    folded: ReadonlySet<number>,
    matchingIds: ReadonlySet<number> | null,
): PackageRow[] {
    return matchingIds === null
        ? rowsOutsideFoldedPackages(rows, folded)
        : matchingRowsWithTheirParents(rows, matchingIds);
}

function rowsOutsideFoldedPackages(
    rows: PackageRow[],
    folded: ReadonlySet<number>,
): PackageRow[] {
    const visible: PackageRow[] = [];
    let hideDeeperThan: number | null = null;

    for (const row of rows) {
        if (hideDeeperThan !== null && row.depth > hideDeeperThan) {
            continue;
        }

        hideDeeperThan = folded.has(row.id) ? row.depth : null;
        visible.push(row);
    }

    return visible;
}

function matchingRowsWithTheirParents(
    rows: PackageRow[],
    matchingIds: ReadonlySet<number>,
): PackageRow[] {
    const byId = new Map(rows.map((row) => [row.id, row]));
    const shown = new Set<number>();

    for (const id of matchingIds) {
        let current = byId.get(id);

        while (current && !shown.has(current.id)) {
            shown.add(current.id);
            current =
                current.parentId === null
                    ? undefined
                    : byId.get(current.parentId);
        }
    }

    return rows.filter((row) => shown.has(row.id));
}

/**
 * The ids of packages that have sub-packages.
 */
export function packagesWithChildren(rows: PackageRow[]): Set<number> {
    return new Set(
        rows
            .map((row) => row.parentId)
            .filter((id): id is number => id !== null),
    );
}

/**
 * The tree with the sub-packages of every package ordered among themselves, so the tree's shape stays
 * and only the order of siblings changes. Rows that compare equal keep the tree order (a stable sort).
 */
export function sortedPackageTree(
    rows: PackageRow[],
    compare: ((a: PackageRow, b: PackageRow) => number) | null,
): PackageRow[] {
    if (compare === null) {
        return rows;
    }

    const ids = new Set(rows.map((row) => row.id));
    const childrenOf = new Map<number | null, PackageRow[]>();

    for (const row of rows) {
        // A row whose parent isn't in the list is shown at the top, rather than being lost.
        const parentId =
            row.parentId !== null && ids.has(row.parentId)
                ? row.parentId
                : null;
        const siblings = childrenOf.get(parentId);

        if (siblings) {
            siblings.push(row);
        } else {
            childrenOf.set(parentId, [row]);
        }
    }

    for (const siblings of childrenOf.values()) {
        siblings.sort(compare);
    }

    const sorted: PackageRow[] = [];
    const addWithChildren = (parentId: number | null): void => {
        for (const row of childrenOf.get(parentId) ?? []) {
            sorted.push(row);
            addWithChildren(row.id);
        }
    };
    addWithChildren(null);

    return sorted;
}
