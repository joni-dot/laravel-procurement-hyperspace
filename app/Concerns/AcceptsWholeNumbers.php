<?php

namespace App\Concerns;

use App\Http\WholeNumberText;

/**
 * For form requests with whole-number fields (days, years, digits): a leading zero is accepted
 * (App\Http\WholeNumberText), so "07" is saved as 7 instead of refused. Messages name the field by its label
 * (wholeNumberMessages()).
 */
trait AcceptsWholeNumbers
{
    /**
     * Call from prepareForValidation(). A field inside a list is named with a *, as in rules():
     * "reminders.*.days_before".
     */
    protected function acceptWholeNumbers(string ...$fields): void
    {
        // Only the form's own data, merged back field by field, so query values and files stay where they are.
        $data = $this->getInputSource()->all();

        foreach ($fields as $field) {
            $this->normalizeField($data, explode('.', $field));
        }

        $topFields = array_unique(array_map(fn (string $field) => explode('.', $field)[0], $fields));
        $this->merge(array_intersect_key($data, array_flip($topFields)));
    }

    /**
     * Add to messages(): one message that names the field by its label and says the whole rule, for whichever
     * of its checks fails ("Digits must be a whole number from 1 to 8."). The label is translated already.
     *
     * @return array<string, string>
     */
    protected function wholeNumberMessages(string $field, string $label, int $min, int $max): array
    {
        $message = __(':label must be a whole number from :min to :max.', ['label' => $label, 'min' => $min, 'max' => $max]);

        return array_fill_keys(
            array_map(fn (string $rule) => "{$field}.{$rule}", ['required', 'integer', 'numeric', 'between', 'min', 'max']),
            $message,
        );
    }

    /**
     * @param  array<mixed>  $data
     * @param  list<string>  $path
     */
    private function normalizeField(array &$data, array $path): void
    {
        $key = array_shift($path);

        foreach ($key === '*' ? array_keys($data) : [$key] as $each) {
            if (! array_key_exists($each, $data)) {
                continue;
            }

            if ($path === []) {
                $data[$each] = WholeNumberText::normalize($data[$each]);
            } elseif (is_array($data[$each])) {
                $this->normalizeField($data[$each], $path);
            }
        }
    }
}
