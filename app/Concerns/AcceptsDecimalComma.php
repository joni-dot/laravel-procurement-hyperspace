<?php

namespace App\Concerns;

use App\Http\DecimalText;

/**
 * For form requests with decimal fields (money, quantities): a decimal comma is read as a dot
 * (App\Http\DecimalText), and a number typed wrongly is refused with a message that says what is wrong:
 * separators between thousands, too many decimals, or not a number at all.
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
     * Add to messages(): the fields' "numeric" and "decimal" rules say what is wrong with the number as typed,
     * since either rule can catch any of it: "1.234,56" and "abc" aren't numeric, while "12.3456", "1e5" and
     * "1,000" (read as 1.000) fail the decimals check.
     *
     * @return array<string, string>
     */
    protected function decimalCommaMessages(int $decimals, string ...$fields): array
    {
        $messages = [];

        foreach ($fields as $field) {
            $message = $this->whatIsWrongWithTheNumber($this->input($field), $decimals);
            $messages["{$field}.numeric"] = $message;
            $messages["{$field}.decimal"] = $message;
        }

        return $messages;
    }

    private function whatIsWrongWithTheNumber(mixed $normalized, int $decimals): string
    {
        if (DecimalText::groupsThousands($normalized)) {
            return __('Type the number without separators between thousands, e.g. 1234,56.');
        }

        if (DecimalText::isPlainNumber($normalized)) {
            return __('Use at most :decimals decimals.', ['decimals' => $decimals]);
        }

        return __('Type a number, e.g. 1234,56.');
    }
}
