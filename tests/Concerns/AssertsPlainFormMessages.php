<?php

namespace Tests\Concerns;

use Illuminate\Support\ViewErrorBag;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Form messages name a field the way the page labels it and use plain words (README "Forms"): never an
 * internal key such as "renewal_term_months" or "category id", and never a programmer's word.
 */
trait AssertsPlainFormMessages
{
    /** What a message must not contain: a snake_case key, a lowercase "id", and words people don't use. */
    private const array UNPLAIN_WORDS = [
        '/\b[a-z]+_[a-z_]+\b/',
        '/\bid\b/',
        '/\binteger\b/i',
        '/\binvalid\b/i',
        '/\bfield format\b/i',
        '/\bgreater than\b/i',
    ];

    /**
     * Asserts the field's message, and that every message the save got is in plain words.
     *
     * @return TestResponse<Response>
     */
    protected function assertPlainMessage(TestResponse $response, string $field, string $message): TestResponse
    {
        $response->assertSessionHasErrors([$field => $message]);

        $errors = session('errors');
        $this->assertInstanceOf(ViewErrorBag::class, $errors);

        foreach ($errors->getBag('default')->all() as $each) {
            foreach (self::UNPLAIN_WORDS as $pattern) {
                $this->assertDoesNotMatchRegularExpression($pattern, $each, "Not in plain words: \"{$each}\"");
            }
        }

        return $response;
    }
}
