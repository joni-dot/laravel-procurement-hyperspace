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

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function thousandsGroupings(): array
    {
        return [
            'a space between thousands' => ['1 234,56', true],
            'a dot between thousands' => ['1.234,56', true],
            'a comma between thousands' => ['1,234.56', true],
            'two commas' => ['1,234,567', true],
            'a space and no decimals' => ['12 345', true],
            'a no-break space between thousands' => ["1\u{00A0}234", true],
            'an apostrophe between thousands' => ["1'234.50", true],
            'a thousand read as three decimals' => ['1.000', true],
            'a negative number' => ['-1 234', true],
            // Not a separator between thousands, so the message must say what is wrong instead.
            'three decimals after a zero' => ['0.001', false],
            'four decimals' => ['12.3456', false],
            'two decimals' => ['12.34', false],
            'a whole number' => ['1234', false],
            'letters' => ['abc', false],
            'a currency sign' => ['€1 234', false],
            'not text' => [1234, false],
        ];
    }

    #[DataProvider('thousandsGroupings')]
    public function test_it_tells_when_thousands_were_grouped_with_a_separator(mixed $typed, bool $expected)
    {
        $this->assertSame($expected, DecimalText::groupsThousands($typed));
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public static function plainNumbers(): array
    {
        return [
            'a whole number' => ['1234', true],
            'a decimal number' => ['12.3456', true],
            'a negative number' => ['-0.5', true],
            'letters' => ['abc', false],
            'an exponent' => ['1e5', false],
            'a trailing comma' => ['12,', false],
            'a unit' => ['12.5kg', false],
            'not text' => [['1'], false],
            // Sent as JSON numbers rather than typed.
            'a number' => [12.345, true],
            'a whole number not as text' => [12, true],
            'not a finite number' => [INF, false],
        ];
    }

    /**
     * A normalized number: a decimal comma has become a dot already.
     */
    #[DataProvider('plainNumbers')]
    public function test_it_tells_a_plain_number_from_other_text(mixed $normalized, bool $expected)
    {
        $this->assertSame($expected, DecimalText::isPlainNumber($normalized));
    }
}
