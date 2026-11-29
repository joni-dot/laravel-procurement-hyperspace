<?php

namespace App\Http;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * The order of a list page, chosen by the person from the columns the page allows. Only the column key
 * comes from the address; the SQL it stands for is written in the controller's allowlist, so request text
 * never reaches the query.
 */
final readonly class ListSort
{
    /**
     * @param  'asc'|'desc'  $direction
     * @param  literal-string  $expression  the SQL to order by, from the controller's allowlist
     */
    public function __construct(
        public string $column,
        public string $direction,
        private string $expression,
    ) {}

    /**
     * Orders by the chosen column with empty values last, then by the row id so pages never overlap.
     *
     * @template TModel of Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public function applyTo(Builder $query, string $idColumn = 'id'): Builder
    {
        $direction = $this->direction === 'desc' ? 'DESC' : 'ASC';

        return $query
            ->orderByRaw($this->expression.' '.$direction.' NULLS LAST')
            ->orderBy($idColumn, $this->direction);
    }

    /**
     * @return array{column: string, direction: 'asc'|'desc'}
     */
    public function toArray(): array
    {
        return ['column' => $this->column, 'direction' => $this->direction];
    }
}
