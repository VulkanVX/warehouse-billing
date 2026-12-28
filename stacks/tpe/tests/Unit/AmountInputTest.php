<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Http\AmountInput;
use App\Http\InvalidInput;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class AmountInputTest extends TestCase
{
    public function test_raw_numbers_and_json_escapes_are_lossless(): void
    {
        self::assertSame(PHP_INT_MAX, AmountInput::parseBody('{"amount":92233720368547758.07}'));
        self::assertSame(120, AmountInput::parseBody('{ "\u0061mount" : "\u0031.20" }'));
        self::assertSame(10, AmountInput::parseBody("{\n\"amount\" : 0.1\n}\r\n"));
    }

    public static function inputErrors(): iterable
    {
        yield ['{"amount":1,"am\u006funt":2}', 400];
        yield ['{"\u0061mount":[1,2],"amount":"3.00"}', 400];
        yield ['{"amount":{"a":1,"a":2}}', 422];
        yield ['{"amount":"1,50"}', 422];
        yield ['{"amount":1,"value":"{\"amount\":2}"}', 422];
        yield ['{"amount":1e2}', 422];
        yield ['{"amount":1.230}', 422];
        yield ['{"amount":[]}', 422];
        yield ['{"amount":0.001}', 422];
        yield ['{"amount":null}', 422];
        yield ['{"amount":"\u0000"}', 422];
        yield ['{"amount":1,}', 400];
        yield ['["amount",1]', 422];
    }

    #[DataProvider('inputErrors')]
    public function test_distinguishes_syntax_and_shape_errors(string $body, int $status): void
    {
        try {
            AmountInput::parseBody($body);
            self::fail('Invalid input accepted');
        } catch (InvalidInput $e) {
            self::assertSame($status, $e->getStatusCode());
        }
    }

    public function test_rejects_repeated_idempotency_headers_even_with_the_same_value(): void
    {
        $request = Request::create('/', 'POST', server: ['CONTENT_TYPE' => 'application/json'], content: '{"amount":2}');
        $request->headers->set('Idempotency-Key', ['a', 'a']);
        $this->expectException(InvalidInput::class);
        AmountInput::from($request);
    }
}
