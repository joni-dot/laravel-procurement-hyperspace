<?php

namespace Tests\Unit\Http;

use App\Http\WholeNumberText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class WholeNumberTextTest extends TestCase
{
    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function typedNumbers(): array
    {
        return [
            'a leading zero' => ['07', '7'],
            'several leading zeros' => ['0042', '42'],
            'a negative number with a leading zero' => ['-07', '-7'],
            'zeros only' => ['000', '0'],
            'a negative zero' => ['-0', '0'],
            'spaces around' => [' 07 ', '7'],
            'a plain number' => ['15', '15'],
            'zero' => ['0', '0'],
            // Left as typed, so the whole-number check refuses them.
            'a decimal comma' => ['2,5', '2,5'],
            'a decimal dot' => ['07.0', '07.0'],
            'a space inside' => ['1 2', '1 2'],
            'a plus sign' => ['+7', '+7'],
            'letters' => ['07 days', '07 days'],
            'empty' => ['', ''],
            'not text' => [['07'], ['07']],
            'a number' => [7, 7],
            'null' => [null, null],
        ];
    }

    #[DataProvider('typedNumbers')]
    public function test_leading_zeros_are_dropped_and_anything_else_stays_as_typed(mixed $typed, mixed $expected)
    {
        $this->assertSame($expected, WholeNumberText::normalize($typed));
    }
}
