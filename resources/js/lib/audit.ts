import { formatDate, formatDateTime } from '@/lib/format';
import { trans } from '@/lib/i18n';
import type { AuditChange, AuditHistoryEntry } from '@/types';

/**
 * Who made an audit entry's change, in words. The platform and the system are never named.
 */
export function auditActorName(entry: AuditHistoryEntry): string {
    switch (entry.actor.type) {
        case 'platform':
            return trans('Platform');
        case 'system':
            return trans('System');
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
