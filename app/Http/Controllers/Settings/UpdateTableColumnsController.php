<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\UpdateTableColumnsRequest;
use App\Tables\ColumnSettings;
use Illuminate\Http\RedirectResponse;
use Illuminate\Validation\ValidationException;

/**
 * Remembers which columns the person has hidden in one list table. Saved quietly from the table's
 * "Columns" menu; the page then reloads only its filters, not the list.
 */
class UpdateTableColumnsController extends Controller
{
    public function __invoke(UpdateTableColumnsRequest $request, ColumnSettings $columnSettings, string $tableKey): RedirectResponse
    {
        abort_if(strlen($tableKey) > ColumnSettings::MAX_TABLE_KEY_LENGTH, 404);

        if (! $columnSettings->hasRoomForAnotherTable($request->user(), $tableKey)) {
            throw ValidationException::withMessages(['hidden_columns' => __('Too many table settings.')]);
        }

        $columnSettings->save($request->user(), $tableKey, $request->hiddenColumns());

        return back();
    }
}
