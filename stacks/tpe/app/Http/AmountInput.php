<?php

declare(strict_types=1);

namespace App\Http;

use App\Shared\EurAmount;
use Illuminate\Http\Request;
use InvalidArgumentException;
use JsonException;

final readonly class AmountInput
{
    public function __construct(public int $cents, public ?string $key) {}

    public static function from(Request $request): self
    {
        $body = $request->getContent();
        if (strlen($body) > 8192) {
            throw new InvalidInput(413, 'body_too_large', 'Request body exceeds 8192 bytes');
        }
        $media = trim(explode(';', (string) $request->header('Content-Type'), 2)[0]);
        if (strcasecmp($media, 'application/json') !== 0) {
            throw new InvalidInput(415, 'unsupported_media_type', 'Expected application/json');
        }
        $keys = $request->headers->all('Idempotency-Key');
        if ($keys !== [] && (count($keys) !== 1 || ! preg_match('/\A[\x21-\x2b\x2d-\x7e]{1,128}\z/', $keys[0]))) {
            throw new InvalidInput(400, 'invalid_key', 'Expected one key of 1–128 visible ASCII bytes without commas');
        }

        return new self(self::parseBody($body), $keys[0] ?? null);
    }

    public static function parseBody(string $body): int
    {
        try {
            $fields = json_decode($body, true, 8192, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new InvalidInput(400, 'invalid_json', 'Malformed JSON');
        }

        if (! is_array($fields) || array_keys($fields) !== ['amount']) {
            throw new InvalidInput(422, 'invalid_amount', 'Expected an object with only an amount field');
        }

        // The only key is "amount", so the first colon is its separator.
        // Keep the original numeric spelling, including any excess precision.
        $raw = trim(substr(rtrim($body), strpos($body, ':') + 1, -1));
        // json_decode merges repeated keys. With two amounts the suffix
        // (e.g. 1,"amount":2) is no longer a single JSON value.
        if (str_contains($raw, ',') && ! json_validate($raw, 8192)) {
            throw new InvalidInput(400, 'invalid_json', 'Duplicate JSON property');
        }

        try {
            return EurAmount::parse(is_string($fields['amount']) ? $fields['amount'] : $raw);
        } catch (InvalidArgumentException $e) {
            throw new InvalidInput(422, 'invalid_amount', $e->getMessage());
        }
    }
}
