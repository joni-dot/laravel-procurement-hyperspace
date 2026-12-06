<?php

namespace App\Audit;

use Illuminate\Database\Eloquent\Model;

/**
 * Records a model's creation, its changes to the fields its auditDefinition() lists, and its deletion in the
 * audit log. The model implements HasAuditDefinition.
 *
 * Model events don't fire for query-builder updates and inserts (Model::query()->update(), DB::table()->insert()),
 * pivot syncs or bulk imports: code that changes records that way records the change itself with AuditLog.
 *
 * @mixin Model
 */
trait Audited
{
    public static function bootAudited(): void
    {
        static::created(fn (Model&HasAuditDefinition $model) => app(AuditLog::class)->recordModel('created', $model));
        static::updated(fn (Model&HasAuditDefinition $model) => app(AuditLog::class)->recordModel('updated', $model));
        static::deleted(fn (Model&HasAuditDefinition $model) => app(AuditLog::class)->recordModel('deleted', $model));
    }
}
