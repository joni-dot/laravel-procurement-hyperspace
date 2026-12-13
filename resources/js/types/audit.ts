/**
 * One field a change touched (App\Audit\AuditTrail). The server writes the words; dates and moments come as
 * ISO strings so the page shows them in the reader's own format. A private field (personal data, free text)
 * says only that it changed.
 */
export type AuditChange = {
    field: string;
    type: 'text' | 'date' | 'datetime' | 'private';
    old: string | null;
    new: string | null;
};

/** One entry of a history page or of the company's audit log. */
export type AuditHistoryEntry = {
    id: number;
    at: string;
    /** A person or an API client by name; the platform, an invited person (who declined) and the system are never named. */
    actor: {
        type: 'user' | 'platform' | 'api_client' | 'invited_person' | 'system';
        name: string | null;
    };
    /** Such as "Updated" or "Archived". */
    event: string;
    /** type is the noun, such as "Supplier"; name is null for a deleted record whose name isn't kept. */
    subject: { type: string; name: string | null; url: string | null };
    changes: AuditChange[];
};
