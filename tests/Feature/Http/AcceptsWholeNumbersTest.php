<?php

namespace Tests\Feature\Http;

use App\Concerns\AcceptsWholeNumbers;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class AcceptsWholeNumbersTest extends TestCase
{
    public function test_leading_zeros_are_dropped_from_the_named_fields_only(): void
    {
        $input = $this->accepted([
            'days' => '07',
            'year' => '02026',
            'note' => '007',
            'reminders' => [['days_before' => '030', 'label' => '05'], ['days_before' => '2,5']],
        ], 'days', 'year', 'reminders.*.days_before');

        $this->assertSame([
            'days' => '7',
            'year' => '2026',
            'note' => '007',
            'reminders' => [['days_before' => '30', 'label' => '05'], ['days_before' => '2,5']],
        ], $input);
    }

    public function test_fields_that_were_not_sent_stay_unsent(): void
    {
        $input = $this->accepted(['reminders' => 'not a list'], 'days', 'reminders.*.days_before', 'missing.*.days');

        $this->assertSame(['reminders' => 'not a list'], $input);
    }

    public function test_query_values_and_files_stay_out_of_the_form_data(): void
    {
        $request = $this->request();
        $request->setMethod('POST');
        $request->query->set('page', '02');
        $request->files->set('file', UploadedFile::fake()->create('offer.pdf'));
        $request->request->replace(['days' => '07', 'note' => '007']);

        $request->accept('days');

        $this->assertSame(['days' => '7', 'note' => '007'], $request->request->all());
        $this->assertSame('02', $request->query('page'));
        $this->assertInstanceOf(UploadedFile::class, $request->file('file'));
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed> the input after acceptWholeNumbers($fields)
     */
    private function accepted(array $input, string ...$fields): array
    {
        $request = $this->request();
        $request->replace($input);
        $request->accept(...$fields);

        return $request->all();
    }

    /**
     * @return FormRequest&object{accept: callable}
     */
    private function request(): FormRequest
    {
        return new class extends FormRequest
        {
            use AcceptsWholeNumbers;

            public function accept(string ...$fields): void
            {
                $this->acceptWholeNumbers(...$fields);
            }
        };
    }
}
