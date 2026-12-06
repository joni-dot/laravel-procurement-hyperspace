<?php

namespace App\Http\Requests\Api;

use App\Concerns\DateValidationRules;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Pagination\Cursor;

/**
 * The paging every API list shares: per_page and the next_cursor of the previous page. Each list pages by
 * its records' id, so a system reading page after page never skips or repeats one.
 */
abstract class CursorPagedRequest extends FormRequest
{
    use DateValidationRules;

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

    /**
     * A moment with its offset, such as 2026-11-01T10:00:00+02:00. Days before 1900 are refused, as the database
     * has no year 0.
     *
     * @return list<string>
     */
    protected function updatedSinceRules(): array
    {
        return ['nullable', 'date', 'after_or_equal:1900-01-01'];
    }

    /**
     * The moment in UTC, as updated_at is stored: compared as sent, a system ahead of UTC would miss the changes
     * between its own clock and UTC.
     */
    public function updatedSince(): ?CarbonInterface
    {
        return $this->date('updated_since')?->utc();
    }

    public function perPage(): int
    {
        return $this->integer('per_page', self::DEFAULT_PER_PAGE);
    }
}
