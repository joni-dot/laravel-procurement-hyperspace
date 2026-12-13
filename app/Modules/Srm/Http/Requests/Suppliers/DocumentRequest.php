<?php

namespace App\Modules\Srm\Http\Requests\Suppliers;

use App\Rules\NoOfficeMacros;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;

class DocumentRequest extends FormRequest
{
    public const int MAX_FILE_SIZE_KB = 20 * 1024;

    /**
     * Word and Excel files are limited to the modern formats without macros. The extension is checked
     * too, because a macro-enabled .xlsm has the same content type as an .xlsx, and so is the content,
     * because the same file renamed .xlsx would pass both.
     *
     * The checks stop at the first refusal, in the order that gives the most useful message: a name of
     * an allowed type whose content can't be opened as one is a damaged file, not a wrong type.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['bail', 'required', 'file', 'extensions:pdf,jpg,jpeg,png,docx,xlsx', 'max:'.self::MAX_FILE_SIZE_KB, new NoOfficeMacros, 'mimes:pdf,jpg,jpeg,png,docx,xlsx'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            // The types as the Upload document dialog's hint names them.
            'file.extensions' => __('Choose a PDF, JPG, PNG, Word (.docx) or Excel (.xlsx) file.'),
            'file.mimes' => __('This file is damaged or could not be opened. Check that it opens on your computer, then upload it again.'),
        ];
    }

    public function uploadedFile(): UploadedFile
    {
        $file = $this->file('file');

        abort_unless($file instanceof UploadedFile, 422);

        return $file;
    }
}
