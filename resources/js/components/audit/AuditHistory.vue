<script setup lang="ts">
import AuditEntryList from '@/components/audit/AuditEntryList.vue';
import AuditLogPagination from '@/components/audit/AuditLogPagination.vue';
import type { AuditHistoryEntry, CursorPaginated } from '@/types';

/**
 * A page of a record's history, newest first (README "Audit log"), with Newer/Older links: a history only grows,
 * so it is never counted. Shared by every history page; the company's audit log adds filters and uses
 * AuditEntryList itself.
 */
defineProps<{
    history: CursorPaginated<AuditHistoryEntry>;
}>();
</script>

<template>
    <div class="flex flex-col gap-4">
        <AuditEntryList :entries="history.data" />

        <AuditLogPagination :paginator="history" />
    </div>
</template>
