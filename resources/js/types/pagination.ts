/**
 * The shape of a Laravel paginator after it is sent to the browser.
 */
export type Paginated<T> = {
    data: T[];
    current_page: number;
    last_page: number;
    per_page: number;
    from: number | null;
    to: number | null;
    total: number;
    prev_page_url: string | null;
    next_page_url: string | null;
};

/**
 * A list that pages with a cursor instead of page numbers, for lists that are never counted (the audit log):
 * only the links to the pages before and after this one.
 */
export type CursorPaginated<T> = {
    data: T[];
    prev_page_url: string | null;
    next_page_url: string | null;
};
