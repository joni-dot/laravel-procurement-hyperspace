/** Records an admin limits a scope to, such as the projects a client may read. */
export type ApiScopeRecords = {
    key: string;
    label: string;
    options: { id: number; label: string }[];
};

export type ApiScopeOption = {
    value: string;
    label: string;
    description: string;
    records: ApiScopeRecords | null;
    /** Gives data that only some roles see in the app; the dialog warns about it. */
    restricted: boolean;
    /** Scopes a client must also have; the dialog ticks them along with this one. */
    requires: string[];
};

export type ApiClientRow = {
    id: string;
    name: string;
    scopes: string[];
    /** Picked record ids by the records' key, for every scope limited to picked records. */
    records: Record<string, number[]>;
    responsible_user_id: number | null;
    responsible_user_name: string | null;
    revoked: boolean;
    last_used_at: string | null;
    created_at: string;
};

export type NewApiClientSecret = {
    client_id: string;
    name: string;
    secret: string;
};
