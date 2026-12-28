<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Shared\EurAmount;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EurAmountTest extends TestCase
{
    public static function validAmounts(): iterable
    {
        yield ['0.01', 1, '0.01'];
        yield ['0.1', 10, '0.10'];
        yield ['0001.20', 120, '1.20'];
        yield ['10', 1000, '10.00'];
        yield ['90071992547409.93', 9_007_199_254_740_993, '90071992547409.93'];
        yield ['92233720368547758.07', PHP_INT_MAX, '92233720368547758.07'];
    }

    #[DataProvider('validAmounts')]
    public function test_exact_round_trip(string $amount, int $cents, string $display): void
    {
        self::assertSame($cents, EurAmount::parse($amount));
        self::assertSame($display, EurAmount::format($cents));
        self::assertSame($cents, EurAmount::parse($display));
    }

    public function test_format_handles_zero_and_signed_journal_bounds(): void
    {
        self::assertSame('0.00', EurAmount::format(0));
        self::assertSame('-0.01', EurAmount::format(-1));
        self::assertSame('-92233720368547758.08', EurAmount::format(PHP_INT_MIN));
    }

    public static function invalidAmounts(): iterable
    {
        foreach (['', '0', '0.00', '00.0', '1.', '.30', '1.230', ' 3 ', '+1', '-0.01', "3\n",
            '1e2', '1,10', '€5', '92233720368547758.08', str_repeat('9', 4096)] as $amount) {
            yield [$amount];
        }
    }

    #[DataProvider('invalidAmounts')]
    public function test_rejects_non_positive_imprecise_and_out_of_range(string $amount): void
    {
        $this->expectException(InvalidArgumentException::class);
        EurAmount::parse($amount);
    }
}
