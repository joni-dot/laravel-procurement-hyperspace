<?php

namespace App\Audit;

/**
 * A model whose saves the audit log records (with the Audited trait).
 */
interface HasAuditDefinition
{
    /**
     * @return AuditDefinition<*>
     */
    public static function auditDefinition(): AuditDefinition;
}
