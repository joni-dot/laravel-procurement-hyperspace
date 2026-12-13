<?php

namespace Tests\Feature\Srm\Contracts;

use App\Companies\CurrentCompany;
use App\Models\Company;
use App\Models\User;
use App\Modules\Srm\Models\Contract;
use App\Modules\Srm\Models\Document;
use App\Modules\Srm\Models\Supplier;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\RefreshDatabase;
use Tests\TestCase;
use ZipArchive;

class DocumentTest extends TestCase
{
    use RefreshDatabase;

    private const string WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml';

    private const string EXCEL = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet.main+xml';

    private const string VBA_PROJECT = 'application/vnd.ms-office.vbaProject';

    private const string MACROS_REFUSED = 'This file contains macros. Save it as a normal .docx or .xlsx file without macros and upload it again.';

    private const string DAMAGED = 'This file is damaged or could not be opened. Check that it opens on your computer, then upload it again.';

    private const string OTHER_TYPE = 'Choose a PDF, JPG, PNG, Word (.docx) or Excel (.xlsx) file.';

    private const string TOO_MANY_PARTS = 'This file has too many parts to check for macros. Save it with fewer pictures or split it into smaller files, then upload it again.';

    private Supplier $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->supplier = Supplier::factory()->create();
        $this->actingAs(User::factory()->buyer()->create());
    }

    public function test_a_buyer_can_upload_a_general_document()
    {
        $this->post(route('suppliers.documents.store', $this->supplier), [
            'file' => UploadedFile::fake()->create('price list.pdf', 100, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $document = Document::sole();

        $this->assertNull($document->contract_id);
        $this->assertSame('price list.pdf', $document->file_name);
        $this->assertStringStartsWith("companies/{$this->company->id}/documents/{$this->supplier->id}/", $document->file_path);
        Storage::disk('local')->assertExists($document->file_path);
        $this->assertSame(auth()->id(), $document->uploaded_by_user_id);
    }

    /**
     * @return array<string, array{string, array<string, string>}>
     */
    public static function officeFiles(): array
    {
        return [
            'word' => ['agreement.docx', ['/word/document.xml' => self::WORD]],
            'excel' => ['prices.xlsx', ['/xl/workbook.xml' => self::EXCEL, '/xl/worksheets/sheet1.xml' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.worksheet+xml']],
        ];
    }

    /**
     * @param  array<string, string>  $contentTypes
     */
    #[DataProvider('officeFiles')]
    public function test_real_word_and_excel_files_are_accepted(string $name, array $contentTypes)
    {
        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => $this->officeFile($name, $contentTypes)])
            ->assertSessionHasNoErrors();

        $this->assertSame($name, Document::sole()->file_name);
    }

    public function test_macro_enabled_office_files_are_rejected()
    {
        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => $this->officeFile('prices.xlsm', ['/xl/workbook.xml' => self::EXCEL])])
            ->assertSessionHasErrors('file');
    }

    /**
     * Files saved with macros (.docm, .xlsm) and then renamed, as Word and Excel mark them, and the
     * same marks moved where a simple check by name would miss them.
     *
     * @return array<string, array{string, array<string, string>, array<string, string>}>
     */
    public static function filesWithMacros(): array
    {
        return [
            'Word with macros renamed .docx' => ['agreement.docx', ['/word/document.xml' => 'application/vnd.ms-word.document.macroEnabled.main+xml', '/word/vbaProject.bin' => self::VBA_PROJECT], []],
            'Excel with macros renamed .xlsx' => ['prices.xlsx', ['/xl/workbook.xml' => 'application/vnd.ms-excel.sheet.macroEnabled.main+xml', '/xl/vbaProject.bin' => self::VBA_PROJECT], []],
            'a macro-enabled template renamed .docx' => ['agreement.docx', ['/word/document.xml' => 'application/vnd.ms-word.template.macroEnabledTemplate.main+xml'], []],
            'macros under another name' => ['agreement.docx', ['/word/document.xml' => self::WORD, '*.bin' => self::VBA_PROJECT], ['word/macros.bin' => 'VBA']],
            'macros without a content type' => ['prices.xlsx', ['/xl/workbook.xml' => self::EXCEL], ['customXml/VBAProject.bin' => 'VBA']],
            'Excel 4.0 macro sheet' => ['prices.xlsx', ['/xl/workbook.xml' => self::EXCEL, '/xl/macrosheets/sheet1.xml' => 'application/vnd.ms-excel.macrosheet+xml'], []],
            'content type written with a character reference' => ['agreement.docx', ['/word/document.xml' => 'application/vnd.ms-word.document.macro&#69;nabled.main+xml'], []],
            'Word with macros named .pdf' => ['agreement.pdf', ['/word/document.xml' => 'application/vnd.ms-word.document.macroEnabled.main+xml', '/word/vbaProject.bin' => self::VBA_PROJECT], []],
        ];
    }

    /**
     * @param  array<string, string>  $contentTypes
     * @param  array<string, string>  $parts
     */
    #[DataProvider('filesWithMacros')]
    public function test_office_files_with_macros_are_rejected_whatever_their_name(string $name, array $contentTypes, array $parts)
    {
        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => $this->officeFile($name, $contentTypes, $parts)])
            ->assertSessionHasErrors(['file' => self::MACROS_REFUSED]);

        $this->assertSame(0, Document::count());
    }

    public function test_a_contract_document_with_macros_is_rejected()
    {
        $contract = Contract::factory()->for($this->supplier)->create();
        $file = $this->officeFile('signed.docx', ['/word/document.xml' => 'application/vnd.ms-word.document.macroEnabled.main+xml', '/word/vbaProject.bin' => self::VBA_PROJECT]);

        $this->post(route('suppliers.contracts.documents.store', [$this->supplier, $contract]), ['file' => $file])
            ->assertSessionHasErrors(['file' => self::MACROS_REFUSED]);

        $this->assertSame(0, Document::count());
    }

    public function test_an_office_file_that_cannot_be_opened_is_rejected()
    {
        $file = $this->officeFile('agreement.docx', ['/word/document.xml' => self::WORD]);
        $bytes = (string) file_get_contents($file->getPathname());
        file_put_contents($file->getPathname(), substr($bytes, 0, intdiv(strlen($bytes), 2)));

        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => $file])
            ->assertSessionHasErrors(['file' => self::DAMAGED]);

        $this->assertSame(0, Document::count());
    }

    /**
     * Files whose name has an allowed extension but whose content can't be opened as that type: the person is
     * told the file is damaged, not given a list of file types their file's name already matches.
     *
     * @return array<string, array{string, string}>
     */
    public static function damagedFiles(): array
    {
        return [
            'a damaged Word file' => ['agreement.docx', "PK\x03\x04".str_repeat("\x00\xFFdamaged", 300)],
            'a text file renamed .docx' => ['agreement.docx', 'Meeting notes, not a Word file.'],
            'a PDF renamed .xlsx' => ['prices.xlsx', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"],
            'a text file renamed .pdf' => ['agreement.pdf', 'Meeting notes, not a PDF.'],
        ];
    }

    #[DataProvider('damagedFiles')]
    public function test_a_damaged_or_renamed_file_is_told_it_could_not_be_opened(string $name, string $content)
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, $content);

        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => new UploadedFile($path, $name, null, null, true)])
            ->assertSessionHasErrors(['file' => self::DAMAGED]);

        $this->assertSame(0, Document::count());
    }

    /**
     * Named the way the Upload document dialog's hint names them, not as a list of extensions.
     *
     * @return array<string, array{string, string}>
     */
    public static function filesOfOtherTypes(): array
    {
        return [
            'a program' => ['run.exe', 'application/x-msdownload'],
            'a web page named as such, whatever its content' => ['agreement.html', 'application/pdf'],
            'a macro-enabled workbook' => ['prices.xlsm', 'application/vnd.ms-excel.sheet.macroEnabled.12'],
            'a file without an extension' => ['agreement', 'application/pdf'],
        ];
    }

    #[DataProvider('filesOfOtherTypes')]
    public function test_a_file_of_a_type_that_is_not_allowed_is_told_which_types_are(string $name, string $mimeType)
    {
        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => UploadedFile::fake()->create($name, 10, $mimeType)])
            ->assertSessionHasErrors(['file' => self::OTHER_TYPE]);
    }

    public function test_a_contract_document_of_a_type_that_is_not_allowed_is_told_which_types_are()
    {
        $contract = Contract::factory()->for($this->supplier)->create();

        $this->post(route('suppliers.contracts.documents.store', [$this->supplier, $contract]), [
            'file' => UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
        ])->assertSessionHasErrors(['file' => self::OTHER_TYPE]);
    }

    public function test_an_office_file_without_its_list_of_content_types_is_rejected()
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'office');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<?xml version="1.0"?><root/>');
        $zip->close();

        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => new UploadedFile($path, 'agreement.docx', null, null, true)])
            ->assertSessionHasErrors('file');

        $this->assertSame(0, Document::count());
    }

    /**
     * Whoever made the file decides what is in it, so the check reads only a bounded part of it.
     *
     * @return array<string, array{array<string, string>, array<string, string>, string}>
     */
    public static function officeFilesTooBigToCheck(): array
    {
        $manyParts = [];

        for ($part = 0; $part < 5_001; $part++) {
            $manyParts["word/media/image{$part}.png"] = '';
        }

        return [
            'too many parts' => [['/word/document.xml' => self::WORD], $manyParts, self::TOO_MANY_PARTS],
            'a huge list of content types' => [['/word/document.xml' => self::WORD.str_repeat(' ', 2 * 1024 * 1024)], [], self::DAMAGED],
            'a list of content types that is not XML' => [['/word/document.xml' => self::WORD.'"<'], [], self::DAMAGED],
            'a list of content types defining entities' => [['/word/document.xml' => self::WORD], ['[Content_Types].xml' => '<?xml version="1.0"?><!DOCTYPE Types [<!ENTITY a "aaaaaaaaaa">]><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Override PartName="/word/document.xml" ContentType="&a;"/></Types>'], self::DAMAGED],
        ];
    }

    /**
     * @param  array<string, string>  $contentTypes
     * @param  array<string, string>  $parts
     */
    #[DataProvider('officeFilesTooBigToCheck')]
    public function test_an_office_file_too_big_or_odd_to_check_is_rejected(array $contentTypes, array $parts, string $message)
    {
        $this->post(route('suppliers.documents.store', $this->supplier), ['file' => $this->officeFile('agreement.docx', $contentTypes, $parts)])
            ->assertSessionHasErrors(['file' => $message]);

        $this->assertSame(0, Document::count());
    }

    public function test_a_file_that_is_not_really_a_pdf_is_rejected()
    {
        $path = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($path, '<html><script>alert(1)</script></html>');

        $this->post(route('suppliers.documents.store', $this->supplier), [
            'file' => new UploadedFile($path, 'harmless.pdf', 'application/pdf', null, true),
        ])->assertSessionHasErrors('file');

        $this->assertSame(0, Document::count());
    }

    public function test_files_that_are_too_big_or_of_other_types_are_rejected()
    {
        foreach ([
            UploadedFile::fake()->create('huge.pdf', 20 * 1024 + 1, 'application/pdf'),
            UploadedFile::fake()->create('logo.svg', 10, 'image/svg+xml'),
            UploadedFile::fake()->create('run.exe', 10, 'application/x-msdownload'),
        ] as $file) {
            $this->post(route('suppliers.documents.store', $this->supplier), ['file' => $file])->assertSessionHasErrors('file');
        }
    }

    public function test_viewers_can_download_general_documents_but_not_contract_documents()
    {
        $contract = Contract::factory()->for($this->supplier)->create();
        $general = $this->storedDocument();
        $contractDocument = $this->storedDocument($contract);

        $this->actingAs(User::factory()->create());

        $this->get(route('suppliers.documents.download', [$this->supplier, $general]))
            ->assertOk()
            ->assertDownload($general->file_name);

        $this->get(route('suppliers.documents.download', [$this->supplier, $contractDocument]))
            ->assertForbidden();
    }

    public function test_viewers_see_only_general_documents_on_the_supplier_page()
    {
        $contract = Contract::factory()->for($this->supplier)->create();
        $this->storedDocument(null, 'general.pdf');
        $this->storedDocument($contract, 'secret-prices.pdf');

        $this->actingAs(User::factory()->create())
            ->get(route('suppliers.show', $this->supplier))
            ->assertDontSee('secret-prices.pdf')
            ->assertInertia(fn ($page) => $page
                ->has('supplier.documents', 1)
                ->where('supplier.documents.0.file_name', 'general.pdf')
                ->missing('supplier.documents.0.file_path')
            );
    }

    public function test_viewers_cannot_upload_or_delete()
    {
        $document = $this->storedDocument();
        $this->actingAs(User::factory()->create());

        $this->post(route('suppliers.documents.store', $this->supplier), [
            'file' => UploadedFile::fake()->create('x.pdf', 10, 'application/pdf'),
        ])->assertForbidden();

        $this->delete(route('suppliers.documents.destroy', [$this->supplier, $document]))->assertForbidden();
        $this->assertModelExists($document);
    }

    public function test_guests_cannot_download()
    {
        $document = $this->storedDocument();
        auth()->logout();

        $this->get(route('suppliers.documents.download', [$this->supplier, $document]))->assertRedirect(route('login'));
    }

    public function test_a_document_cannot_be_reached_through_another_supplier()
    {
        $document = $this->storedDocument();
        $other = Supplier::factory()->create();

        $this->get(route('suppliers.documents.download', [$other, $document]))->assertNotFound();
        $this->delete(route('suppliers.documents.destroy', [$other, $document]))->assertNotFound();
        $this->assertModelExists($document);
    }

    public function test_a_document_of_another_company_is_not_found()
    {
        $otherCompany = Company::factory()->create();
        $theirs = app(CurrentCompany::class)->runAs($otherCompany, fn () => Document::factory()->create());
        Storage::disk('local')->put($theirs->file_path, 'their file');

        $this->get(route('suppliers.documents.download', [$this->supplier, $theirs]))->assertNotFound();
        $this->get(route('suppliers.documents.download', [$theirs->supplier_id, $theirs]))->assertNotFound();
        $this->delete(route('suppliers.documents.destroy', [$theirs->supplier_id, $theirs]))->assertNotFound();
        Storage::disk('local')->assertExists($theirs->file_path);
    }

    public function test_documents_of_an_archived_supplier_cannot_be_deleted()
    {
        $document = $this->storedDocument();
        $this->supplier->archived_at = now();
        $this->supplier->save();

        $this->delete(route('suppliers.documents.destroy', [$this->supplier, $document]))->assertForbidden();
        $this->assertModelExists($document);
    }

    public function test_deleting_a_document_removes_the_file()
    {
        $document = $this->storedDocument();

        $this->delete(route('suppliers.documents.destroy', [$this->supplier, $document]));

        $this->assertModelMissing($document);
        Storage::disk('local')->assertMissing($document->file_path);
    }

    public function test_deleting_a_contract_removes_its_documents_and_files_but_not_general_ones()
    {
        $contract = Contract::factory()->for($this->supplier)->create();
        $contract->reminders()->create(['days_before' => 14, 'remind_on' => today()]);
        $contractDocument = $this->storedDocument($contract);
        $general = $this->storedDocument();

        $this->delete(route('suppliers.contracts.destroy', [$this->supplier, $contract]))
            ->assertRedirect(route('suppliers.show', $this->supplier));

        $this->assertModelMissing($contract);
        $this->assertModelMissing($contractDocument);
        Storage::disk('local')->assertMissing($contractDocument->file_path);
        $this->assertModelExists($general);
        Storage::disk('local')->assertExists($general->file_path);
        $this->assertDatabaseCount('contract_reminders', 0);
    }

    public function test_a_contract_document_is_attached_to_the_contract()
    {
        $contract = Contract::factory()->for($this->supplier)->create();

        $this->post(route('suppliers.contracts.documents.store', [$this->supplier, $contract]), [
            'file' => UploadedFile::fake()->create('signed.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->get(route('suppliers.contracts.show', [$this->supplier, $contract]))
            ->assertInertia(fn ($page) => $page->where('contract.documents.0.file_name', 'signed.pdf'));

        $this->get(route('suppliers.show', $this->supplier))
            ->assertInertia(fn ($page) => $page->has('supplier.documents', 0));
    }

    public function test_the_file_name_is_kept_readable_and_a_long_one_keeps_its_extension()
    {
        $this->post(route('suppliers.documents.store', $this->supplier), [
            'file' => UploadedFile::fake()->create("price\u{202E}fdp.exe\u{200B}.pdf", 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $this->post(route('suppliers.documents.store', $this->supplier), [
            'file' => UploadedFile::fake()->create(str_repeat('ä', 300).'.pdf', 10, 'application/pdf'),
        ])->assertSessionHasNoErrors();

        $names = Document::query()->orderBy('id')->pluck('file_name');

        $this->assertSame('pricefdp.exe.pdf', $names[0]);
        $this->assertSame(str_repeat('ä', 251).'.pdf', $names[1]);
    }

    private function storedDocument(?Contract $contract = null, ?string $fileName = null): Document
    {
        $document = Document::factory()->create([
            'supplier_id' => $this->supplier->id,
            'contract_id' => $contract?->id,
            'file_name' => $fileName ?? fake()->word().'.pdf',
        ]);

        Storage::disk('local')->put($document->file_path, '%PDF-1.4');

        return $document;
    }

    /**
     * Word and Excel files are zip archives, so this builds a real one rather than faking its type.
     *
     * @param  array<string, string>  $contentTypes  part name or "*.extension" => content type
     * @param  array<string, string>  $parts  path in the zip => content
     */
    private function officeFile(string $name, array $contentTypes, array $parts = []): UploadedFile
    {
        $path = (string) tempnam(sys_get_temp_dir(), 'office');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', self::contentTypesXml($contentTypes));
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships/>');

        foreach (array_keys($contentTypes) as $part) {
            if (! str_starts_with($part, '*.')) {
                $parts[ltrim($part, '/')] ??= '<?xml version="1.0"?><root/>';
            }
        }

        foreach ($parts as $part => $content) {
            $zip->addFromString($part, $content);
        }

        $zip->close();

        return new UploadedFile($path, $name, null, null, true);
    }

    /**
     * @param  array<string, string>  $contentTypes
     */
    private static function contentTypesXml(array $contentTypes): string
    {
        $types = '<Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/>'
            .'<Default Extension="xml" ContentType="application/xml"/>';

        foreach ($contentTypes as $part => $type) {
            $types .= str_starts_with($part, '*.')
                ? '<Default Extension="'.substr($part, 2).'" ContentType="'.$type.'"/>'
                : '<Override PartName="'.$part.'" ContentType="'.$type.'"/>';
        }

        return '<?xml version="1.0" encoding="UTF-8" standalone="yes"?>'
            .'<Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types">'.$types.'</Types>';
    }
}
