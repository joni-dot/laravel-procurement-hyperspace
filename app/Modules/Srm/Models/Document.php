<?php

namespace App\Modules\Srm\Models;

use App\Audit\AuditDefinition;
use App\Audit\Audited;
use App\Audit\HasAuditDefinition;
use App\Companies\BelongsToCompany;
use App\Modules\Srm\Database\Factories\DocumentFactory;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A file belonging to a contract, or to the supplier in general when contract_id is empty.
 *
 * @property int $id
 * @property int $supplier_id
 * @property int|null $contract_id
 * @property int|null $uploaded_by_user_id
 * @property string $file_path
 * @property string $file_name
 * @property string $file_mime_type
 * @property int $file_size
 */
#[UseFactory(DocumentFactory::class)]
class Document extends Model implements HasAuditDefinition
{
    use Audited;
    use BelongsToCompany;

    /** @use HasFactory<DocumentFactory> */
    use HasFactory;

    /**
     * Recorded by its file name; who uploaded it is the entry's own actor. A contract's documents carry its
     * contract_id, so they show in its history and only to people who may see contract details.
     *
     * @return AuditDefinition<self>
     */
    public static function auditDefinition(): AuditDefinition
    {
        return AuditDefinition::forModel(self::class, 'srm.document', __('Document'))
            ->text('file_name', __('File'))
            ->ignore(['supplier_id', 'contract_id', 'uploaded_by_user_id', 'file_path', 'file_mime_type', 'file_size'])
            ->label(fn (self $document) => $document->file_name)
            ->context(fn (self $document) => ['supplier_id' => $document->supplier_id, 'contract_id' => $document->contract_id]);
    }

    /**
     * @return BelongsTo<Supplier, $this>
     */
    public function supplier(): BelongsTo
    {
        return $this->belongsTo(Supplier::class);
    }

    public function isContractDocument(): bool
    {
        return $this->contract_id !== null;
    }
}
