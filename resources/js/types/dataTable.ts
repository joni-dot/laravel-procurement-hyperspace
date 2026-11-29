export type SortDirection = 'asc' | 'desc';

/** The order of a list, as the page address carries it: ?sort=<column>&direction=<asc|desc>. */
export type TableSort = {
    column: string;
    direction: SortDirection;
};

export type DataTableColumn = {
    /** The row field it shows, and the name the server knows it by for sorting and hiding. */
    key: string;
    label: string;
    /** The server (or the page, for a list loaded whole) can order by this column. */
    sortable?: boolean;
    /** Default true. The first column and the actions column stay, so the row keeps its link and its menu. */
    hideable?: boolean;
    align?: 'left' | 'right';
    /** Keep the heading for screen readers only, as for an actions column. */
    hideLabel?: boolean;
    /** Extra classes for the column's cells, such as a width or `whitespace-nowrap`. */
    class?: string;
};
