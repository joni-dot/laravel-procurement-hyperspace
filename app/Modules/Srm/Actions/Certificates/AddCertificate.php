<?php

namespace App\Modules\Srm\Actions\Certificates;

use App\Modules\Srm\Api\WritableSupplier;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\CertificateFields;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Adds a certificate another system sends, with the reminders the app's form starts with.
 */
class AddCertificate
{
    public function __construct(private readonly SaveCertificate $saveCertificate) {}

    /**
     * @param  array<string, mixed>  $attributes  checked with CertificateFields
     */
    public function handle(int $supplierId, array $attributes): Certificate
    {
        return DB::transaction(function () use ($supplierId, $attributes): Certificate {
            // A system that got no answer sends the same certificate again. The supplier is locked, so by now the
            // first request has either saved its certificate, and SaveCertificate refuses this one, or not started.
            $supplier = $this->lockSupplier($supplierId);
            CertificateFields::keepType($attributes['certificate_type_id']);

            return $this->saveCertificate->handle($supplier->certificates()->make(), $attributes, CertificateFields::DEFAULT_REMINDER_DAYS, null);
        });
    }

    /**
     * The supplier is named in the body, so one that is gone since the fields were checked is a wrong field, not a
     * wrong address.
     */
    private function lockSupplier(int $supplierId): Supplier
    {
        try {
            return WritableSupplier::lock($supplierId);
        } catch (ModelNotFoundException) {
            throw ValidationException::withMessages(['supplier_id' => trans('validation.exists', ['attribute' => __('supplier')])]);
        }
    }
}
