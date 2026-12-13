import { formatDate, formatDateTime } from '@/lib/format';
import { trans } from '@/lib/i18n';
import type { AuditChange, AuditHistoryEntry } from '@/types';

/**
 * Who made an audit entry's change, in words. The platform, the system and an invited person who declined (they
 * never joined) are never named; another system that changed it through the API is named by its API client.
 */
export function auditActorName(entry: AuditHistoryEntry): string {
    switch (entry.actor.type) {
        case 'platform':
            return trans('Platform');
        case 'system':
            return trans('System');
        case 'invited_person':
            return trans('Invited person');
        case 'api_client':
            return entry.actor.name === null
                ? trans('API client')
                : trans('API: :name', { name: entry.actor.name });
        default:
            return entry.actor.name ?? trans('Unknown person');
    }
}

/**
 * One side of a change (its old or new value) in the reader's own date and time format.
 */
export function auditChangeValue(
    change: AuditChange,
    value: string | null,
): string {
    if (value === null) {
        return trans('(empty)');
    }

    switch (change.type) {
        case 'date':
            return formatDate(value);
        case 'datetime':
            return formatDateTime(value);
        default:
            return value;
    }
}
