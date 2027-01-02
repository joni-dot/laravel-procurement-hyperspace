<?php

namespace App\Modules\Srm\Actions\Certificates;

use App\Modules\Srm\Api\WritableSupplier;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Suppliers\CertificateFields;
use Illuminate\Support\Facades\DB;

/**
 * Changes only the fields another system sends, over the certificate as it is now. Its file stays, and so do its
 * reminders, which move with a new expiry date.
 */
class ChangeCertificate
{
    public function __construct(private readonly SaveCertificate $saveCertificate) {}

    /**
     * @param  array<string, mixed>  $attributes  only the fields sent, checked with CertificateFields
     */
    public function handle(Certificate $certificate, array $attributes): Certificate
    {
        return DB::transaction(function () use ($certificate, $attributes): Certificate {
            WritableSupplier::lock($certificate->supplier_id);

            if (array_key_exists('certificate_type_id', $attributes)) {
                CertificateFields::keepType($attributes['certificate_type_id']);
            }

            return $this->saveCertificate->handle($certificate, $attributes, null, null);
        });
    }
}
