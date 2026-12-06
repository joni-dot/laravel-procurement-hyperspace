<?php

namespace App\Http\Requests\Api;

use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;

/**
 * The paging every API list shares: per_page and the next_cursor of the previous page. Each list pages by
 * its records' id, so a system reading page after page never skips or repeats one.
 */
abstract class CursorPagedRequest extends FormRequest
{
    public const int DEFAULT_PER_PAGE = 100;

    public const int MAX_PER_PAGE = 200;

    /**
     * @return array<string, list<mixed>>
     */
    protected function pagingRules(): array
    {
        return [
            'per_page' => ['nullable', 'integer', 'min:1', 'max:'.self::MAX_PER_PAGE],
            'cursor' => ['nullable', 'string', 'max:500', $this->madeByAnIdOrderedList(...)],
        ];
    }

    /**
     * A cursor these lists make holds a whole-number id. Anything else would reach the database as is.
     */
    private function madeByAnIdOrderedList(string $attribute, mixed $value, Closure $fail): void
    {
        $cursor = Cursor::fromEncoded($value);

        if (! is_int($cursor?->toArray()['id'] ?? null)) {
            $fail(__('Use the next_cursor of the previous page.'));
        }
    }

    public function perPage(): int
    {
        return $this->integer('per_page', self::DEFAULT_PER_PAGE);
    }
}
