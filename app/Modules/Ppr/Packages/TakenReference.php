<?php

namespace App\Modules\Ppr\Packages;

use Closure;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Validation\ValidationException;

final class TakenReference
{
    /**
     * The reference is checked before saving, but another request (a system retrying after a timeout) can save the
     * same one in between. The database refuses it; the system gets the same answer as for any taken reference.
     *
     * @template TResult
     *
     * @param  Closure(): TResult  $save
     * @param  string  $field  where the reference is in the request, for the message
     * @return TResult
     *
     * @throws ValidationException when another package took the reference
     */
    public static function refuse(Closure $save, string $field = 'external_reference'): mixed
    {
        try {
            return $save();
        } catch (UniqueConstraintViolationException $exception) {
            if ($exception->index !== 'packages_external_reference_unique') {
                throw $exception;
            }

            throw ValidationException::withMessages([$field => PackageApiFields::referenceTakenMessage()]);
        }
    }
}
