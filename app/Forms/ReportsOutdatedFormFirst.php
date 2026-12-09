<?php

namespace App\Forms;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Validation\ValidationException;

/**
 * For the form request of an edit form with a version (FormVersion): when the save fails its checks and the
 * form is also outdated, only the outdated message is given. Errors about the old values may no longer apply
 * (a milestone removed meanwhile), and Reload is what the person needs either way. Runs after authorization;
 * the controller still checks the version again with the record locked.
 */
trait ReportsOutdatedFormFirst
{
    /**
     * The values the form shows, as they are saved now; null when there is nothing to compare (a new record).
     *
     * @return array<mixed>|null
     */
    abstract protected function currentFormValues(): ?array;

    abstract protected function outdatedFormMessage(): string;

    protected function failedValidation(Validator $validator): void
    {
        $current = $this->currentFormValues();

        if ($current !== null && ! FormVersion::matches($this->input(FormVersion::FIELD), $current)) {
            throw ValidationException::withMessages([FormVersion::FIELD => $this->outdatedFormMessage()])
                ->errorBag($this->errorBag)
                ->redirectTo($this->getRedirectUrl());
        }

        parent::failedValidation($validator);
    }
}
