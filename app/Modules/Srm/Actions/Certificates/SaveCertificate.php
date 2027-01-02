<?php

namespace App\Modules\Srm\Actions\Certificates;

use App\Audit\AuditLog;
use App\Companies\CurrentCompany;
use App\Files\UploadedFileName;
use App\Files\Uploads;
use App\Modules\Srm\Actions\Reminders\SyncReminders;
use App\Modules\Srm\Models\Certificate;
use App\Modules\Srm\Models\Supplier;
use App\Modules\Srm\Suppliers\CertificateFields;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use LogicException;
use Throwable;

class SaveCertificate
{
    public function __construct(
        private readonly SyncReminders $syncReminders,
        private readonly CurrentCompany $currentCompany,
        private readonly AuditLog $auditLog,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes  saved over the certificate as it is now
     * @param  list<int>|null  $reminderDays  null keeps the days it has; they move with a new expiry date
     */
    public function handle(Certificate $certificate, array $attributes, ?array $reminderDays, ?UploadedFile $file): Certificate
    {
        $replacedFilePath = null;
        $storedFilePath = $file?->store($this->folderFor($certificate), Uploads::diskName());

        try {
            DB::transaction(function () use ($certificate, $attributes, $reminderDays, $file, $storedFilePath, &$replacedFilePath) {
                $this->lockAsItIsNow($certificate);
                $replacedFilePath = $file ? $certificate->file_path : null;
                $certificate->fill($attributes);
                CertificateFields::checkDateOrder($certificate);
                $this->refuseOneAddedBefore($certificate);

                if ($file && $storedFilePath) {
                    $certificate->file_path = $storedFilePath;
                    $certificate->file_name = UploadedFileName::of($file);
                    $certificate->file_mime_type = $file->getMimeType();
                    $certificate->file_size = $file->getSize() ?: null;
                }

                $savedDays = $this->savedReminderDays($certificate);
                $reminderDays ??= $savedDays;
                $reminders = [array_map(strval(...), $savedDays), $certificate->expires_on === null ? [] : array_map(strval(...), $reminderDays)];

                $this->auditLog->withListChanges($certificate, ['reminders' => $reminders], function () use ($certificate, $reminderDays) {
                    $certificate->save();
                    $this->syncReminders->handle($certificate->reminders(), $certificate->expires_on, $reminderDays);
                });
            });
        } catch (Throwable $exception) {
            if ($storedFilePath) {
                Uploads::disk()->delete($storedFilePath);
            }

            throw $exception;
        }

        if ($replacedFilePath) {
            // The certificate is already saved with its new file, so a storage outage must not fail
            // the request; rescue() reports it, and the old file left behind is harmless.
            rescue(fn () => Uploads::disk()->delete($replacedFilePath));
        }

        return $certificate;
    }

    /**
     * Two saves at once wait for each other on the certificate, before either touches its reminders, so the second
     * works from what the first saved. One that was deleted meanwhile is not found.
     */
    private function lockAsItIsNow(Certificate $certificate): void
    {
        if ($certificate->exists) {
            $current = Certificate::query()->lockForUpdate()->findOrFail($certificate->id);
            $certificate->setRawAttributes($current->getAttributes(), sync: true);
        }
    }

    /**
     * A person and a system, or two presses of Save, may add the same certificate at the same moment. The supplier is
     * locked first, as the API does (WritableSupplier), so the second sees what the first saved. Only a number tells
     * that it is the same one; a renewed certificate may keep its number, but not its expiry date.
     */
    private function refuseOneAddedBefore(Certificate $certificate): void
    {
        if ($certificate->exists || $certificate->reference === null) {
            return;
        }

        Supplier::query()->whereKey($certificate->supplier_id)->lock('for no key update')->value('id');

        $isAddedBefore = Certificate::query()
            ->where('supplier_id', $certificate->supplier_id)
            ->where('certificate_type_id', $certificate->certificate_type_id)
            ->where('reference', $certificate->reference)
            ->where('expires_on', $certificate->expires_on?->toDateString())
            ->exists();

        if ($isAddedBefore) {
            throw ValidationException::withMessages([
                'reference' => __('This supplier already has a certificate of this type with this number and expiry date.'),
            ]);
        }
    }

    /**
     * The days before expiry its reminders are set for now, for the audit log: no reminder without an expiry date.
     *
     * @return list<int>
     */
    private function savedReminderDays(Certificate $certificate): array
    {
        return $certificate->exists ? array_values($certificate->reminders()->pluck('days_before')->all()) : [];
    }

    /**
     * Each company's files have a folder of their own, so they can be exported or removed together.
     * A new certificate gets its company when saved, which is the company open now.
     */
    private function folderFor(Certificate $certificate): string
    {
        $companyId = $certificate->company_id ?? $this->currentCompany->id()
            ?? throw new LogicException('A certificate can only be saved inside a company.');

        return "companies/{$companyId}/certificates/{$certificate->supplier_id}";
    }
}
