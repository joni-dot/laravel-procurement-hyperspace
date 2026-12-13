<?php

namespace Tests\Unit\Http;

use App\Http\SeparatorMeaning;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class SeparatorMeaningTest extends TestCase
{
    /**
     * @return array<string, array{string, SeparatorMeaning, string}>
     */
    public static function chosenMeanings(): array
    {
        return [
            'a thousand' => ['2.125', SeparatorMeaning::Thousands, '2125'],
            'one thousand' => ['1.000', SeparatorMeaning::Thousands, '1000'],
            'tens of thousands' => ['12.250', SeparatorMeaning::Thousands, '12250'],
            'a negative thousand' => ['-1.500', SeparatorMeaning::Thousands, '-1500'],
            'three decimals' => ['2.125', SeparatorMeaning::Decimals, '2.125'],
            'three decimals of one' => ['1.000', SeparatorMeaning::Decimals, '1.000'],
        ];
    }

    #[DataProvider('chosenMeanings')]
    public function test_a_number_that_could_be_either_is_read_as_the_chosen_meaning(string $normalized, SeparatorMeaning $meaning, string $read)
    {
        $this->assertSame($read, $meaning->read($normalized));
    }

    public function test_numbers_that_cannot_be_a_thousand_stay_as_they_are()
    {
        foreach (['2.25', '1000', '0.125', '1234.567', '1.234,5', 'abc'] as $normalized) {
            $this->assertSame($normalized, SeparatorMeaning::Thousands->read($normalized));
            $this->assertSame($normalized, SeparatorMeaning::Decimals->read($normalized));
        }
    }
}
