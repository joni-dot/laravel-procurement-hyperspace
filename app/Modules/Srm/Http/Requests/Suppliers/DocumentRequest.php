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
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'file' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png,docx,xlsx', 'extensions:pdf,jpg,jpeg,png,docx,xlsx', 'max:'.self::MAX_FILE_SIZE_KB, new NoOfficeMacros],
        ];
    }

    public function uploadedFile(): UploadedFile
    {
        $file = $this->file('file');

        abort_unless($file instanceof UploadedFile, 422);

        return $file;
    }
}
