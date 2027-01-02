<?php

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\ValidationException;
use Illuminate\Validation\Validator;
use stdClass;

/**
 * A change another system sends (POST, PUT or PATCH). Only the writable fields may be sent: any other key is
 * refused, never ignored, so the system learns that its change didn't happen. Only the JSON body counts: fields in
 * the address are refused, as they would end up in logs. A subclass that has its own prepareForValidation() or
 * after() calls this one's too.
 */
abstract class JsonWriteRequest extends FormRequest
{
    /**
     * @return list<string>
     */
    abstract protected function writableFields(): array;

    /**
     * @return list<callable(Validator): void>
     */
    public function after(): array
    {
        return [
            function (Validator $validator): void {
                foreach (array_diff(array_keys($this->body()), $this->writableFields()) as $key) {
                    $validator->errors()->add((string) $key, __("This field can't be set through the API."));
                }

                foreach (array_keys($this->query()) as $key) {
                    $validator->errors()->add((string) $key, __('Send the fields in the JSON body, not in the address.'));
                }
            },
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function validationData(): array
    {
        return $this->body();
    }

    protected function prepareForValidation(): void
    {
        $this->refuseBodyThatIsNotAnObject();
    }

    /**
     * The fields of the JSON body; never the address.
     *
     * @return array<array-key, mixed>
     */
    protected function body(): array
    {
        return $this->isJson() ? $this->json()->all() : [];
    }

    protected function wasSent(string $field): bool
    {
        return array_key_exists($field, $this->body());
    }

    /**
     * A body Laravel can't read as JSON would otherwise count as an empty change, and the change would seem made.
     * Of fields sent as a form, PHP may leave no content at all, only the fields it read from it.
     * Many JSON libraries write an empty object as [].
     */
    private function refuseBodyThatIsNotAnObject(): void
    {
        $content = $this->getContent();
        $body = $this->isJson() ? json_decode($content) : null;
        $isForm = ! $this->isJson() && ($this->request->count() > 0 || $this->files->count() > 0);

        if ($isForm || ($content !== '' && ! ($body instanceof stdClass || $body === []))) {
            throw ValidationException::withMessages(['body' => __('The body must be a JSON object.')]);
        }
    }
}
