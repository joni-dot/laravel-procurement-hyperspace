<?php

namespace Tests\Feature\Audit\Fixtures;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use Illuminate\Database\Eloquent\Model;

/**
 * A stand-in audited model for the audit log's own tests, on the categories table, so they don't depend on
 * what any module records.
 *
 * @property int $id
 * @property string $name
 */
class AuditedCategory extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    public const string SUBJECT_TYPE = 'test.category';

    /** Set by a test to record the name as private. */
    public static bool $nameIsPrivate = false;

    /** The history column's id as the model holds it: a number, or the text a form sent. */
    public static int|string $supplierId = 7;

    protected $table = 'categories';

    protected $guarded = [];

    public static function auditDefinition(): AuditDefinition
    {
        $definition = AuditDefinition::forModel(self::class, self::SUBJECT_TYPE, 'Category')
            ->label(fn (self $category) => $category->name)
            ->context(fn (self $category) => ['supplier_id' => self::$supplierId]);

        return self::$nameIsPrivate
            ? $definition->private('name', 'Name')
            : $definition->text('name', 'Name');
    }
}
