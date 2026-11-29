<?php

namespace App\Http\Requests\Settings;

use App\Tables\ColumnSettings;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateTableColumnsRequest extends FormRequest
{
    /**
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'hidden_columns' => ['present', 'array', 'max:'.ColumnSettings::MAX_HIDDEN_COLUMNS],
            'hidden_columns.*' => ['string', 'regex:'.ColumnSettings::COLUMN_PATTERN, 'distinct'],
        ];
    }

    /**
     * @return list<string>
     */
    public function hiddenColumns(): array
    {
        /** @var list<string> $columns */
        $columns = $this->validated('hidden_columns');

        return $columns;
    }
}
