<?php

namespace Tests\Unit\Http;

use App\Http\DecimalText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class DecimalTextTest extends TestCase
{
    /**
     * @return array<string, array{mixed, mixed}>
     */
    public static function typedNumbers(): array
    {
        return [
            'a decimal comma' => ['1234,56', '1234.56'],
            'a decimal dot' => ['1234.56', '1234.56'],
            'a whole number' => ['1234', '1234'],
            'spaces around' => [' 12,5 ', '12.5'],
            'a negative number' => ['-3,5', '-3.5'],
            // Left as typed, so the number check refuses them: a separator between thousands could be either.
            'a space between thousands' => ['1 234,56', '1 234,56'],
            'a dot between thousands' => ['1.234,56', '1.234,56'],
            'a comma between thousands' => ['1,234.56', '1,234.56'],
            'two commas' => ['1,234,567', '1,234,567'],
            'nothing before the comma' => [',5', ',5'],
            'letters' => ['12,5 kg', '12,5 kg'],
            'empty' => ['', ''],
            'not text' => [['12,5'], ['12,5']],
            'null' => [null, null],
        ];
    }

    #[DataProvider('typedNumbers')]
    public function test_a_decimal_comma_becomes_a_dot_and_anything_else_stays_as_typed(mixed $typed, mixed $expected)
    {
        $this->assertSame($expected, DecimalText::normalize($typed));
    }
}
