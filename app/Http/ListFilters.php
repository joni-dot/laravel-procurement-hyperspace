<?php

namespace App\Http;

use BackedEnum;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Reads the filters of a list page from the address. A filter is text, so anything else (such as a
 * list, from "?search[]=") counts as no filter rather than breaking the page.
 */
final class ListFilters
{
    public const int MAX_SEARCH_LENGTH = 100;

    public static function search(Request $request, string $key = 'search'): string
    {
        return Str::limit(trim(self::text($request, $key)), self::MAX_SEARCH_LENGTH, '');
    }

    /**
     * @template TEnum of BackedEnum
     *
     * @param  class-string<TEnum>  $enumClass  a string-backed enum
     * @return TEnum|null
     */
    public static function choice(Request $request, string $key, string $enumClass): ?BackedEnum
    {
        $value = self::text($request, $key);

        return $value === '' ? null : $enumClass::tryFrom($value);
    }

    /**
     * The order of a list: "?sort=name&direction=desc". A column that isn't in the allowlist, or a
     * direction other than asc or desc, means the default order.
     *
     * @param  non-empty-array<string, literal-string>  $sortable  column key as the page names it => the SQL to order by, written in code
     * @param  'asc'|'desc'  $defaultDirection
     */
    public static function sort(Request $request, array $sortable, string $default, string $defaultDirection = 'asc'): ListSort
    {
        $column = self::text($request, 'sort');
        $direction = self::text($request, 'direction');

        if (! array_key_exists($column, $sortable)) {
            $column = $default;
            $direction = $defaultDirection;
        }

        if (! in_array($direction, ['asc', 'desc'], true)) {
            $direction = $defaultDirection;
        }

        return new ListSort($column, $direction, $sortable[$column]);
    }

    private static function text(Request $request, string $key): string
    {
        $value = $request->input($key);

        return is_string($value) ? $value : '';
    }
}
