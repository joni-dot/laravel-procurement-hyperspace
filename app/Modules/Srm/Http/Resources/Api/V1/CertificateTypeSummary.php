<?php

namespace App\Modules\Srm\Http\Resources\Api\V1;

use App\Modules\Srm\Models\CertificateType;

/**
 * A certificate type as the API shows it: in the list of types and inside each certificate.
 */
final class CertificateTypeSummary
{
    /** For eager loading: `->with('type:'.CertificateTypeSummary::COLUMNS)`. */
    public const string COLUMNS = 'id,name,is_required';

    /**
     * @return array{id: int, name: string, is_required: bool}
     */
    public static function of(CertificateType $type): array
    {
        return [
            'id' => $type->id,
            'name' => $type->name,
            'is_required' => $type->is_required,
        ];
    }
}
