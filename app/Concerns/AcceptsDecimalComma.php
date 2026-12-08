<?php

namespace App\Concerns;

use App\Http\DecimalText;

/**
 * For form requests with decimal fields (money, quantities): a decimal comma is read as a dot
 * (App\Http\DecimalText), and a number typed with separators between thousands is refused with a
 * message that says how to type it.
 */
trait AcceptsDecimalComma
{
    /**
     * Call from prepareForValidation().
     */
    protected function acceptDecimalComma(string ...$fields): void
    {
        foreach ($fields as $field) {
            if ($this->has($field)) {
                $this->merge([$field => DecimalText::normalize($this->input($field))]);
            }
        }
    }

    /**
     * Add to messages(): the fields' "numeric" and "decimal" rules say what a number here may look like, since
     * either can be what went wrong: "1.234,56" and "abc" aren't numeric, "12.3456" and "1,000" (read as
     * 1.000) have more decimals than money allows.
     *
     * @return array<string, string>
     */
    protected function decimalCommaMessages(int $decimals, string ...$fields): array
    {
        $message = __('Type the number with at most :decimals decimals after a comma or dot, and no separators between thousands, e.g. 1234,56.', ['decimals' => $decimals]);
        $messages = [];

        foreach ($fields as $field) {
            $messages["{$field}.numeric"] = $message;
            $messages["{$field}.decimal"] = $message;
        }

        return $messages;
    }
}
