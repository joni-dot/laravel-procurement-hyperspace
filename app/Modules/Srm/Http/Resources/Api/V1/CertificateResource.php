<?php

namespace App\Modules\Srm\Http\Resources\Api\V1;

use App\Modules\Srm\Models\Certificate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Lists every field on purpose, so new columns never reach other systems by accident.
 * The file is only named: where it is stored, its content and the reminders stay inside the app.
 *
 * @property Certificate $resource
 */
class CertificateResource extends JsonResource
{
    /** Never the stored path of the file: a list doesn't even load it. */
    private const array COLUMNS = [
        'certificates.id', 'certificates.supplier_id', 'certificates.certificate_type_id', 'certificates.reference',
        'certificates.issued_on', 'certificates.expires_on', 'certificates.file_name', 'certificates.file_mime_type',
        'certificates.file_size', 'certificates.created_at', 'certificates.updated_at',
    ];

    /**
     * @param  Builder<Certificate>  $query
     * @return Builder<Certificate>
     */
    public static function selectWhatItShows(Builder $query): Builder
    {
        return $query->select(self::COLUMNS)->with(self::relations());
    }

    /**
     * @return list<string>
     */
    public static function relations(): array
    {
        return ['supplier:'.SupplierSummary::COLUMNS, 'type:'.CertificateTypeSummary::COLUMNS];
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $certificate = $this->resource;

        return [
            'id' => $certificate->id,
            'supplier' => SupplierSummary::of($certificate->supplier),
            'certificate_type' => CertificateTypeSummary::of($certificate->type),
            'reference' => $certificate->reference,
            'issued_on' => $certificate->issued_on?->toDateString(),
            'expires_on' => $certificate->expires_on?->toDateString(),
            'status' => $certificate->status()->value,
            'file' => $certificate->file_name === null ? null : [
                'name' => $certificate->file_name,
                'size' => $certificate->file_size,
                'mime_type' => $certificate->file_mime_type,
            ],
            'created_at' => $certificate->created_at?->toIso8601String(),
            'updated_at' => $certificate->updated_at?->toIso8601String(),
        ];
    }
}
